<?php

namespace AcMarche\Travaux\Spreadsheet;

use AcMarche\Travaux\Entity\CategoryPlanning;
use AcMarche\Travaux\Entity\Employe;
use AcMarche\Travaux\Planning\Correction\CorrectedTask;
use AcMarche\Travaux\Planning\Correction\PlanningCorrector;
use AcMarche\Travaux\Planning\DateProvider;
use AcMarche\Travaux\Repository\InterventionPlanningRepository;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export annuel du planning avec durées corrigées (chevauchements, absences)
 * et points d'attention signalés par le consultant.
 */
class PlanningCorrectedXlsGenerator
{
    private const COLOR_HEADER = 'DDEBF7';
    private const COLOR_CORRECTED = 'FCE4D6';
    private const COLOR_ALERT = 'FFF2CC';

    /** @var array<int, array<string, string>> */
    private array $absencesByEmploye = [];

    public function __construct(
        private InterventionPlanningRepository $interventionPlanningRepository,
        private DateProvider $dateProvider,
        private PlanningCorrector $planningCorrector,
    ) {
    }

    public function generate(int $year, ?CategoryPlanning $categoryPlanning): Spreadsheet
    {
        $rows = $this->correctYear($year, $categoryPlanning);

        $spreadsheet = new Spreadsheet();
        $this->writeDetail($spreadsheet->getActiveSheet(), $rows, $year, $categoryPlanning);
        $this->writeTotals($spreadsheet->createSheet(), $rows);
        $this->writeMethod($spreadsheet->createSheet());
        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Le chevauchement est calculé sur toutes les équipes (un ouvrier peut être planifié dans deux équipes),
     * seules les tâches de l'équipe demandée sont ensuite conservées.
     *
     * @return array<int, array{date: string, employe: Employe, task: CorrectedTask}>
     */
    private function correctYear(int $year, ?CategoryPlanning $categoryPlanning): array
    {
        $rows = [];
        foreach ($this->dateProvider->allDaysOfYear($year) as $day) {
            $date = $day->format('Y-m-d');
            $byEmploye = [];
            $employes = [];
            foreach ($this->interventionPlanningRepository->findPlanningByDayAndCategory($day->toDateTime()) as $intervention) {
                foreach ($intervention->getEmployes() as $employe) {
                    $byEmploye[$employe->getId()][] = $intervention;
                    $employes[$employe->getId()] = $employe;
                }
            }
            foreach ($byEmploye as $employeId => $interventions) {
                $employe = $employes[$employeId];
                $absence = $this->getAbsences($employe)[$date] ?? null;
                foreach ($this->planningCorrector->correctDay($interventions, $absence) as $task) {
                    if ($categoryPlanning && $task->intervention->category?->getId() !== $categoryPlanning->getId()) {
                        continue;
                    }
                    $rows[] = ['date' => $date, 'employe' => $employe, 'task' => $task];
                }
            }
        }

        usort($rows, fn(array $a, array $b) => [$a['employe']->nom, $a['employe']->prenom, $a['date'], $a['task']->slot[0] ?? 0]
            <=> [$b['employe']->nom, $b['employe']->prenom, $b['date'], $b['task']->slot[0] ?? 0]);

        return $rows;
    }

    /**
     * @return array<string, string> date => raison
     */
    private function getAbsences(Employe $employe): array
    {
        if (!isset($this->absencesByEmploye[$employe->getId()])) {
            $days = [];
            foreach ($employe->getAbsences() as $absence) {
                foreach ($this->dateProvider->daysBetween2Dates($absence->date_begin, $absence->date_end) as $date) {
                    $days[$date->format('Y-m-d')] = $absence->raison;
                }
            }
            $this->absencesByEmploye[$employe->getId()] = $days;
        }

        return $this->absencesByEmploye[$employe->getId()];
    }

    private function writeDetail(Worksheet $sheet, array $rows, int $year, ?CategoryPlanning $categoryPlanning): void
    {
        $sheet->setTitle('Prestations corrigées');
        $sheet
            ->setCellValue('A1', 'Commune: Marche-en-Famenne')
            ->setCellValue('A2', 'Equipe: '.($categoryPlanning?->name ?? 'Toutes'))
            ->setCellValue('A3', 'Année: '.$year)
            ->setCellValue('A4', 'Généré le: '.date('d/m/Y'))
            ->setCellValue('A5', 'Signature/Cachet: ');
        $sheet->getStyle('A1:A3')->getFont()->setBold(true);

        $headers = [
            'Date', 'Ouvrier', 'Equipe', 'N° tâche', 'Description tâche', 'Localisation', 'Plage encodée',
            'Durée encodée (h)', 'Plage(s) retenue(s)', 'Durée retenue (h)', 'Correction appliquée', 'Points d\'attention',
        ];
        $this->writeHeader($sheet, $headers, 7);

        $line = 8;
        foreach ($rows as $row) {
            /** @var CorrectedTask $task */
            $task = $row['task'];
            $intervention = $task->intervention;
            $sheet->fromArray([
                \DateTime::createFromFormat('Y-m-d', $row['date'])->format('d/m/Y'),
                $row['employe']->nom.' '.$row['employe']->prenom,
                $intervention->category?->name,
                $intervention->getId(),
                trim((string)$intervention->description),
                $intervention->lieu,
                $intervention->horaire?->nom,
                round($task->encodedMinutes() / 60, 2),
                $task->segmentsLabel(),
                round($task->retainedMinutes() / 60, 2),
                implode("\n", $task->corrections),
                implode("\n", array_unique($task->alerts)),
            ], null, 'A'.$line, true);

            if ($task->isCorrected()) {
                $this->fill($sheet, 'I'.$line.':K'.$line, self::COLOR_CORRECTED);
            }
            if ($task->alerts !== []) {
                $this->fill($sheet, 'L'.$line, self::COLOR_ALERT);
            }
            $line++;
        }

        $last = max(8, $line - 1);
        $sheet->getStyle('H8:H'.$last)->getNumberFormat()->setFormatCode('0.00');
        $sheet->getStyle('J8:J'.$last)->getNumberFormat()->setFormatCode('0.00');
        $sheet->getStyle('A8:L'.$last)->getAlignment()->setVertical(Alignment::VERTICAL_TOP);
        $sheet->getStyle('E8:E'.$last)->getAlignment()->setWrapText(true);
        $sheet->getStyle('K8:L'.$last)->getAlignment()->setWrapText(true);

        $sheet->setCellValue('G'.($line + 1), 'Total');
        $sheet->setCellValue('H'.($line + 1), '=SUBTOTAL(9,H8:H'.$last.')');
        $sheet->setCellValue('J'.($line + 1), '=SUBTOTAL(9,J8:J'.$last.')');
        $sheet->getStyle('G'.($line + 1).':J'.($line + 1))->getFont()->setBold(true);
        $sheet->getStyle('H'.($line + 1).':J'.($line + 1))->getNumberFormat()->setFormatCode('0.00');

        foreach (['A' => 11, 'B' => 24, 'C' => 20, 'D' => 9, 'E' => 60, 'F' => 25, 'G' => 13, 'H' => 10, 'I' => 24, 'J' => 10, 'K' => 40, 'L' => 45] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->setAutoFilter('A7:L'.$last);
        $sheet->freezePane('C8');
    }

    private function writeTotals(Worksheet $sheet, array $rows): void
    {
        $sheet->setTitle('Totaux par ouvrier');
        $totals = [];
        foreach ($rows as $row) {
            /** @var CorrectedTask $task */
            $task = $row['task'];
            $name = $row['employe']->nom.' '.$row['employe']->prenom;
            $totals[$name] ??= ['days' => [], 'encoded' => 0, 'retained' => 0, 'corrected' => 0, 'alerts' => 0];
            $totals[$name]['days'][$row['date']] = true;
            $totals[$name]['encoded'] += $task->encodedMinutes();
            $totals[$name]['retained'] += $task->retainedMinutes();
            $totals[$name]['corrected'] += $task->isCorrected() ? 1 : 0;
            $totals[$name]['alerts'] += $task->alerts !== [] ? 1 : 0;
        }
        ksort($totals);

        $this->writeHeader($sheet, [
            'Ouvrier', 'Jours planifiés', 'Heures encodées', 'Heures retenues', 'Ecart (h)', 'Tâches corrigées',
            'Tâches avec point d\'attention',
        ], 1);
        $line = 2;
        foreach ($totals as $name => $total) {
            $sheet->fromArray([
                $name,
                count($total['days']),
                round($total['encoded'] / 60, 2),
                round($total['retained'] / 60, 2),
                round(($total['encoded'] - $total['retained']) / 60, 2),
                $total['corrected'],
                $total['alerts'],
            ], null, 'A'.$line, true);
            $line++;
        }
        $sheet->setCellValue('A'.$line, 'Total');
        foreach (['B', 'C', 'D', 'E', 'F', 'G'] as $column) {
            $sheet->setCellValue($column.$line, '=SUM('.$column.'2:'.$column.($line - 1).')');
        }
        $sheet->getStyle('A'.$line.':G'.$line)->getFont()->setBold(true);
        $sheet->getStyle('C2:E'.$line)->getNumberFormat()->setFormatCode('0.00');
        $sheet->getColumnDimension('A')->setWidth(28);
        foreach (['B', 'C', 'D', 'E', 'F', 'G'] as $column) {
            $sheet->getColumnDimension($column)->setWidth(16);
        }
        $sheet->freezePane('A2');
    }

    private function writeMethod(Worksheet $sheet): void
    {
        $sheet->setTitle('Méthode');
        $lines = [
            ['Méthode de correction'],
            [],
            ['Plages horaires', 'Les durées sont déduites de l\'intitulé de l\'horaire encodé (ex. "7h00-16h00" = 9h00).'],
            ['Chevauchements', 'Lorsque plusieurs tâches d\'un même ouvrier se recouvrent le même jour, le créneau commun n\'est compté qu\'une fois. La tâche la plus courte (tâche ponctuelle) conserve sa plage ; la tâche plus longue est raccourcie ou scindée autour d\'elle. Le calcul tient compte des tâches de toutes les équipes.'],
            ['Créneaux identiques', 'Si deux tâches ont exactement la même plage, le temps est réparti à parts égales (signalé "à vérifier").'],
            ['Tâches recouvertes', 'Une tâche entièrement recouverte par d\'autres tâches plus courtes n\'est pas comptée (signalé "à vérifier").'],
            ['Absences', 'Les lignes "En 4/5", congé, maladie... ne sont pas comptées comme prestations. Les autres tâches du même ouvrier ce jour-là sont signalées, ainsi que les tâches planifiées un jour d\'absence encodée.'],
            ['Journées > 9h', 'Signalées dans les points d\'attention après correction des chevauchements.'],
            ['Localisation', 'Signalée si trop générale ("Marche", "Commune", "Villages", "Ensemble de la commune"...) ou si plusieurs lieux sont regroupés. A préciser : village, rue ou bâtiment.'],
            ['Tâches regroupées', 'Signalées si la description contient plusieurs tâches (plusieurs lignes "-" ou "+"). A scinder lorsque les tâches n\'ont pas la même éligibilité.'],
            ['Pointage', 'Les heures pointées (badgeage) ne sont pas disponibles dans l\'application : la cohérence planning / pointage reste à vérifier.'],
            [],
            ['Couleurs', 'Orange : durée corrigée. Jaune : point d\'attention.'],
        ];
        $sheet->fromArray($lines, null, 'A1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A3:A13')->getFont()->setBold(true);
        $sheet->getColumnDimension('A')->setWidth(22);
        $sheet->getColumnDimension('B')->setWidth(110);
        $sheet->getStyle('A3:B13')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
    }

    private function writeHeader(Worksheet $sheet, array $headers, int $line): void
    {
        $sheet->fromArray($headers, null, 'A'.$line);
        $range = 'A'.$line.':'.chr(ord('A') + count($headers) - 1).$line;
        $sheet->getStyle($range)->getFont()->setBold(true);
        $sheet->getStyle($range)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $this->fill($sheet, $range, self::COLOR_HEADER);
    }

    private function fill(Worksheet $sheet, string $range, string $color): void
    {
        $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($color);
    }
}
