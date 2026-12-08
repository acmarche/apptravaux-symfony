<?php

namespace AcMarche\Travaux\Planning\Correction;

use AcMarche\Travaux\Entity\InterventionPlanning;

/**
 * Une tâche d'un ouvrier pour un jour donné, avec sa durée retenue après correction.
 */
class CorrectedTask
{
    /**
     * Plages retenues en minutes depuis minuit, ex. [[420, 660], [720, 960]].
     * @var array<int, array{0: int, 1: int}>
     */
    public array $segments = [];
    /** @var string[] */
    public array $corrections = [];
    /** @var string[] */
    public array $alerts = [];

    /**
     * @param array{0: int, 1: int}|null $slot plage encodée en minutes, null si l'horaire est illisible
     */
    public function __construct(
        public readonly InterventionPlanning $intervention,
        public readonly ?array $slot,
    ) {
    }

    public function encodedMinutes(): int
    {
        return $this->slot ? $this->slot[1] - $this->slot[0] : 0;
    }

    public function retainedMinutes(): int
    {
        return array_sum(array_map(fn(array $segment) => $segment[1] - $segment[0], $this->segments));
    }

    public function segmentsLabel(): string
    {
        return implode(
            ' + ',
            array_map(
                fn(array $segment) => PlanningCorrector::formatMinutes($segment[0]).'-'.PlanningCorrector::formatMinutes($segment[1]),
                $this->segments
            )
        );
    }

    public function isCorrected(): bool
    {
        return $this->corrections !== [];
    }
}
