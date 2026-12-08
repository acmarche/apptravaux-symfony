<?php

namespace AcMarche\Travaux\Planning\Correction;

use AcMarche\Travaux\Entity\InterventionPlanning;

/**
 * Corrige les durées des tâches d'un ouvrier sur une journée, selon les remarques du consultant
 * (réduction de précompte professionnel pour travail en équipe) :
 * - les plages qui se chevauchent ne sont comptées qu'une fois : la tâche la plus courte (ponctuelle)
 *   garde son créneau, la tâche plus longue est raccourcie ou scindée ;
 * - les absences encodées comme tâche ("En 4/5", congé...) ne comptent pas ;
 * - les localisations trop générales et les tâches regroupées sont signalées.
 */
class PlanningCorrector
{
    public const MAX_MINUTES_PER_DAY = 9 * 60;

    private const ABSENCE_PATTERN = '/\b4\/5\b|\bcong[ée]s?\b|\bmalade\b|\bmaladie\b|\babsent/iu';
    private const GENERIC_PLACE_PATTERN = '/^(marche|marche[- ]en[- ]famenne|villages?|entit[ée]|divers|tout|partout)$/u';

    /**
     * Interprète un intitulé d'horaire ("7h00-16h00", "06h00 - 12h00") en minutes depuis minuit.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function parseHoraire(?string $label): ?array
    {
        if ($label === null || !preg_match('/^\s*(\d{1,2})h(\d{2})\s*-\s*(\d{1,2})h(\d{2})\s*$/', $label, $matches)) {
            return null;
        }
        $begin = (int)$matches[1] * 60 + (int)$matches[2];
        $end = (int)$matches[3] * 60 + (int)$matches[4];

        return $end > $begin ? [$begin, $end] : null;
    }

    public static function formatMinutes(int $minutes): string
    {
        return sprintf('%dh%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * @param InterventionPlanning[] $interventions toutes les tâches de l'ouvrier ce jour, toutes équipes confondues
     * @param string|null $absenceReason raison si une absence est encodée pour l'ouvrier ce jour
     * @return CorrectedTask[]
     */
    public function correctDay(array $interventions, ?string $absenceReason = null): array
    {
        $tasks = array_map(
            fn(InterventionPlanning $intervention) => new CorrectedTask(
                $intervention,
                self::parseHoraire($intervention->horaire?->nom)
            ),
            $interventions
        );

        $worked = [];
        $absenceTask = false;
        foreach ($tasks as $task) {
            $this->checkLocation($task);
            $this->checkGrouped($task);
            if (!$task->slot) {
                $task->alerts[] = 'Horaire manquant ou illisible';
                $task->corrections[] = 'Non comptée (pas de plage horaire)';
                continue;
            }
            if ($this->isAbsence($task)) {
                $task->corrections[] = 'Absence encodée comme tâche : non comptée';
                $absenceTask = true;
                continue;
            }
            if (preg_match(self::ABSENCE_PATTERN, (string)$task->intervention->description)) {
                $task->alerts[] = 'Absence ou départ anticipé mentionné dans la description : vérifier la durée des ouvriers concernés';
            }
            $worked[] = $task;
        }

        $this->allocate($worked);

        $total = 0;
        foreach ($worked as $task) {
            $total += $task->retainedMinutes();
        }
        foreach ($worked as $task) {
            if ($absenceTask) {
                $task->alerts[] = 'Ouvrier aussi renseigné absent (4/5, congé...) ce jour';
            }
            if ($absenceReason) {
                $task->alerts[] = 'Absence encodée ce jour : '.$absenceReason;
            }
            if ($total > self::MAX_MINUTES_PER_DAY) {
                $task->alerts[] = 'Journée > 9h après correction ('.self::formatMinutes($total).')';
            }
        }

        return $tasks;
    }

    /**
     * Les tâches les plus courtes sont servies en premier ; chaque tâche ne garde que la partie
     * de sa plage qui n'est pas déjà occupée. Les tâches à plage identique se partagent le temps libre.
     *
     * @param CorrectedTask[] $tasks
     */
    private function allocate(array $tasks): void
    {
        $groups = [];
        foreach ($tasks as $task) {
            $groups[$task->slot[0].'-'.$task->slot[1]][] = $task;
        }
        uasort($groups, fn(array $a, array $b) => [$a[0]->encodedMinutes(), $a[0]->slot[0]]
            <=> [$b[0]->encodedMinutes(), $b[0]->slot[0]]);

        $occupied = [];
        foreach ($groups as $group) {
            $free = $this->subtract($group[0]->slot, $occupied);
            $parts = $this->splitEqually($free, count($group));
            foreach ($group as $index => $task) {
                $task->segments = $parts[$index];
                $occupied = array_merge($occupied, $task->segments);
            }
            $this->describe($group);
        }
    }

    /**
     * @param CorrectedTask[] $group
     */
    private function describe(array $group): void
    {
        $count = count($group);
        foreach ($group as $task) {
            if ($task->retainedMinutes() === $task->encodedMinutes()) {
                continue;
            }
            if ($task->retainedMinutes() === 0) {
                $task->corrections[] = 'Entièrement recouverte par d\'autres tâches : non comptée';
                $task->alerts[] = 'À vérifier : tâche sans créneau propre';
            } elseif ($count > 1) {
                $task->corrections[] = sprintf('Même créneau que %d autre(s) tâche(s) : temps réparti à parts égales', $count - 1);
                $task->alerts[] = 'À vérifier : répartition réelle inconnue';
            } elseif (count($task->segments) > 1) {
                $task->corrections[] = 'Scindée autour d\'une tâche ponctuelle';
            } else {
                $task->corrections[] = 'Raccourcie (chevauchement avec une autre tâche)';
            }
        }
    }

    /**
     * "Sont en 4/5", "Nicolas est en congé", "Dieudonné P, Diet Jf sont en 4/5" : la ligne est une absence.
     * "Grille parking + fontaines Raymond en 4/5 apm", "Stéphane finit à 12h40 (4/5)" : tâche réelle avec une remarque.
     */
    private function isAbsence(CorrectedTask $task): bool
    {
        $firstLine = trim(strtok(trim((string)$task->intervention->description), "\n") ?: '');
        if (!preg_match(self::ABSENCE_PATTERN, $firstLine)) {
            return false;
        }

        return preg_match('/^(sont|est|en)\b/iu', $firstLine) || !preg_match('/[:+!\-(]/u', $firstLine);
    }

    private function checkLocation(CorrectedTask $task): void
    {
        $place = mb_strtolower(trim(preg_replace('/\s+/', ' ', (string)$task->intervention->lieu)));
        if ($place === '') {
            $task->alerts[] = 'Localisation manquante';
        } elseif (preg_match(self::GENERIC_PLACE_PATTERN, $place)
            || str_contains($place, 'ensemble')
            || str_contains($place, 'commune')
            || str_contains($place, 'villages')) {
            $task->alerts[] = 'Localisation trop générale (préciser village, rue ou bâtiment)';
        } elseif (preg_match('/\+|,| - | et /u', $place)) {
            $task->alerts[] = 'Plusieurs lieux pour une même tâche';
        }
    }

    private function checkGrouped(CorrectedTask $task): void
    {
        $description = (string)$task->intervention->description;
        $dashLines = preg_match_all('/^\s*-\s*\S/m', $description);
        if ($dashLines > 1 || str_contains($description, ' + ')) {
            $task->alerts[] = 'Plusieurs tâches regroupées (scinder si éligibilité différente)';
        }
    }

    /**
     * @param array{0: int, 1: int} $slot
     * @param array<int, array{0: int, 1: int}> $occupied
     * @return array<int, array{0: int, 1: int}>
     */
    private function subtract(array $slot, array $occupied): array
    {
        usort($occupied, fn(array $a, array $b) => $a[0] <=> $b[0]);
        $free = [];
        $cursor = $slot[0];
        foreach ($occupied as [$begin, $end]) {
            if ($end <= $cursor || $begin >= $slot[1]) {
                continue;
            }
            if ($begin > $cursor) {
                $free[] = [$cursor, $begin];
            }
            $cursor = max($cursor, $end);
        }
        if ($cursor < $slot[1]) {
            $free[] = [$cursor, $slot[1]];
        }

        return $free;
    }

    /**
     * Découpe le temps libre en $count parts consécutives de même durée.
     *
     * @param array<int, array{0: int, 1: int}> $free
     * @return array<int, array<int, array{0: int, 1: int}>>
     */
    private function splitEqually(array $free, int $count): array
    {
        $parts = array_fill(0, $count, []);
        if ($count === 1) {
            $parts[0] = $free;

            return $parts;
        }

        $total = array_sum(array_map(fn(array $segment) => $segment[1] - $segment[0], $free));
        $share = intdiv($total, $count);
        $index = 0;
        $remaining = $share;
        foreach ($free as [$begin, $end]) {
            while ($begin < $end) {
                $length = $index === $count - 1 ? $end - $begin : min($remaining, $end - $begin);
                $parts[$index][] = [$begin, $begin + $length];
                $begin += $length;
                $remaining -= $length;
                if ($remaining <= 0 && $index < $count - 1) {
                    $index++;
                    $remaining = $share;
                }
            }
        }

        return $parts;
    }
}
