<?php

namespace App\Tests\Planning;

use AcMarche\Travaux\Entity\Horaire;
use AcMarche\Travaux\Entity\InterventionPlanning;
use AcMarche\Travaux\Planning\Correction\PlanningCorrector;
use PHPUnit\Framework\TestCase;

class PlanningCorrectorTest extends TestCase
{
    private PlanningCorrector $corrector;

    protected function setUp(): void
    {
        $this->corrector = new PlanningCorrector();
    }

    public function testParseHoraire(): void
    {
        self::assertSame([420, 960], PlanningCorrector::parseHoraire('7h00-16h00'));
        self::assertSame([360, 720], PlanningCorrector::parseHoraire('06h00 - 12h00'));
        self::assertNull(PlanningCorrector::parseHoraire('journée'));
        self::assertNull(PlanningCorrector::parseHoraire(null));
    }

    public function testPonctualTaskSplitsMainTask(): void
    {
        // Boutet 15/04 : "continuer les fiches" 7h-16h + "bouger le piano" 11h-12h
        [$main, $piano] = $this->corrector->correctDay([
            $this->task('continuer les fiches', '7h00-16h00'),
            $this->task('bouger le piano à l\'église', '11h00-12h00'),
        ]);

        self::assertSame('7h00-11h00 + 12h00-16h00', $main->segmentsLabel());
        self::assertSame(480, $main->retainedMinutes());
        self::assertSame(60, $piano->retainedMinutes());
        self::assertFalse($piano->isCorrected());
    }

    public function testMorningOverlapShortensLongTask(): void
    {
        // Demelenne 19/09 : tarmac à froid 7h-12h + tarmac à chaud 7h-16h
        [$froid, $chaud] = $this->corrector->correctDay([
            $this->task('tarmac à froid', '7h00-12h00'),
            $this->task('tarmac à chaud', '7h00-16h00'),
        ]);

        self::assertSame(300, $froid->retainedMinutes());
        self::assertSame('12h00-16h00', $chaud->segmentsLabel());
    }

    public function testFullyCoveredTaskIsNotCounted(): void
    {
        // Heymans 20/05 : praticables 7h-14h + formation 14h-16h + derbygum 7h-16h
        [$praticables, $formation, $derbygum] = $this->corrector->correctDay([
            $this->task('reconduire les praticables', '07h00-14h00'),
            $this->task('Formation EPI', '14h00-16h00'),
            $this->task('Derbygum liquide', '7h00-16h00'),
        ]);

        self::assertSame(420, $praticables->retainedMinutes());
        self::assertSame(120, $formation->retainedMinutes());
        self::assertSame(0, $derbygum->retainedMinutes());
        self::assertNotEmpty($derbygum->alerts);
    }

    public function testIdenticalSlotsAreSharedEqually(): void
    {
        [$a, $b] = $this->corrector->correctDay([
            $this->task('tâche a', '7h00-16h00'),
            $this->task('tâche b', '7h00-16h00'),
        ]);

        self::assertSame('7h00-11h30', $a->segmentsLabel());
        self::assertSame('11h30-16h00', $b->segmentsLabel());
    }

    public function testAbsenceIsNotCounted(): void
    {
        [$absence, $work] = $this->corrector->correctDay([
            $this->task('En 4/5', '7h00-16h00'),
            $this->task('Réparation véhicule', '8h00-17h00'),
        ]);

        self::assertSame(0, $absence->retainedMinutes());
        self::assertSame(540, $work->retainedMinutes());
        self::assertContains('Ouvrier aussi renseigné absent (4/5, congé...) ce jour', $work->alerts);
    }

    public function testEarlyLeaveNoteIsCountedWithAlert(): void
    {
        [$task] = $this->corrector->correctDay([
            $this->task("Arrosage des fleurs annuelles\nStéphane finit à 12h40 (4/5 tps)", '7h00-16h00'),
        ]);

        self::assertSame(540, $task->retainedMinutes());
        self::assertStringContainsString('départ anticipé', implode(' ', $task->alerts));
    }

    public function testAbsenceNoteInsideRealTaskIsCounted(): void
    {
        [$grille, $absents] = $this->corrector->correctDay([
            $this->task('Grille parking dalaidenne + fontaines Raymond en 4/5 apm', '7h00-12h00'),
            $this->task('Dieudonné Pascal Diet Jf sont en 4/5', '12h45-16h00'),
        ]);

        self::assertSame(300, $grille->retainedMinutes());
        self::assertSame(0, $absents->retainedMinutes());
    }

    public function testLocationAndGroupedAlerts(): void
    {
        [$vague, $multiple, $grouped, $ok] = $this->corrector->correctDay([
            $this->task('taille', '7h00-9h00', 'Marche-en-Famenne'),
            $this->task('sacs', '9h00-10h00', 'Marloie + Gerny'),
            $this->task('taille des haies + collecte des poubelles', '10h00-12h00', 'Rue du Commerce, Aye'),
            $this->task('brosser le village', '12h45-16h00', 'Lignières'),
        ]);

        self::assertStringContainsString('trop générale', implode(' ', $vague->alerts));
        self::assertContains('Plusieurs lieux pour une même tâche', $multiple->alerts);
        self::assertStringContainsString('regroupées', implode(' ', $grouped->alerts));
        self::assertSame([], $ok->alerts);
    }

    private function task(string $description, string $horaire, string $lieu = 'Aye'): InterventionPlanning
    {
        $intervention = new InterventionPlanning();
        $intervention->description = $description;
        $intervention->lieu = $lieu;
        $intervention->horaire = new Horaire();
        $intervention->horaire->nom = $horaire;

        return $intervention;
    }
}
