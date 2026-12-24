<?php

namespace App\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTime;

class ColombianHolidayService
{
    /**
     * Cache en memoria de festivos por año.
     *
     * @var array<int, array<string, string>>
     */
    protected array $holidaysCache = [];

    /**
     * Determina si una fecha dada es día festivo oficial en Colombia.
     */
    public function isHoliday(CarbonInterface|string|DateTime $date): bool
    {
        $carbonDate = $this->toCarbon($date);
        $dateStr = $carbonDate->toDateString();
        $year = (int) $carbonDate->year;

        $holidays = $this->getHolidaysForYear($year);

        return isset($holidays[$dateStr]);
    }

    /**
     * Retorna el nombre del día festivo si la fecha es festiva, o null si no lo es.
     */
    public function getHolidayName(CarbonInterface|string|DateTime $date): ?string
    {
        $carbonDate = $this->toCarbon($date);
        $dateStr = $carbonDate->toDateString();
        $year = (int) $carbonDate->year;

        $holidays = $this->getHolidaysForYear($year);

        return $holidays[$dateStr] ?? null;
    }

    /**
     * Determina si una fecha dada es un día hábil (lunes a viernes, no festivo).
     */
    public function isBusinessDay(CarbonInterface|string|DateTime $date): bool
    {
        $carbonDate = $this->toCarbon($date);

        // Si es sábado (6) o domingo (7/0 en Carbon), no es hábil
        if ($carbonDate->isWeekend()) {
            return false;
        }

        // Si es festivo oficial en Colombia, no es hábil
        return !$this->isHoliday($carbonDate);
    }

    /**
     * Calcula el siguiente día hábil a partir de una fecha dada.
     * 
     * Para una ejecución en Sábado:
     * - Evalúa el Lunes siguiente.
     * - Si el Lunes es hábil (no festivo), retorna el Lunes.
     * - Si el Lunes es festivo (puente), evalúa el Martes (o el siguiente día hábil disponible).
     */
    public function getNextBusinessDay(CarbonInterface|string|DateTime $startDate): Carbon
    {
        $current = $this->toCarbon($startDate)->copy()->addDay();

        // Avanzar día por día hasta encontrar el primer día hábil (no fin de semana y no festivo)
        while (!$this->isBusinessDay($current)) {
            $current->addDay();
        }

        return $current;
    }

    /**
     * Retorna todos los días festivos de Colombia para un año específico (Ley 51 de 1983 - Ley Emiliani).
     *
     * @return array<string, string> Mapa en formato 'YYYY-MM-DD' => 'Nombre del Festivo'
     */
    public function getHolidaysForYear(int $year): array
    {
        if (isset($this->holidaysCache[$year])) {
            return $this->holidaysCache[$year];
        }

        $holidays = [];

        $add = function (string $dateStr, string $name) use (&$holidays) {
            $holidays[$dateStr] = $name;
        };

        // Helper para festivos de Ley Emiliani: si no caen en lunes, se trasladan al siguiente lunes
        $addEmiliani = function (int $month, int $day, string $name) use ($year, $add) {
            $date = Carbon::createFromDate($year, $month, $day);
            if ($date->dayOfWeekIso !== 1) { // 1 = Lunes
                $date->next(CarbonInterface::MONDAY);
            }
            $add($date->toDateString(), $name);
        };

        // 1. Festivos Fijos (6 festivos que nunca se trasladan)
        $add(sprintf('%04d-01-01', $year), 'Año Nuevo');
        $add(sprintf('%04d-05-01', $year), 'Día del Trabajo');
        $add(sprintf('%04d-07-20', $year), 'Día de la Independencia de Colombia');
        $add(sprintf('%04d-08-07', $year), 'Batalla de Boyacá');
        $add(sprintf('%04d-12-08', $year), 'Inmaculada Concepción');
        $add(sprintf('%04d-12-25', $year), 'Navidad');

        // 2. Festivos de fecha fija pero trasladados al siguiente lunes por Ley Emiliani (7 festivos)
        $addEmiliani(1, 6, 'Reyes Magos');
        $addEmiliani(3, 19, 'Día de San José');
        $addEmiliani(6, 29, 'San Pedro y San Pablo');
        $addEmiliani(8, 15, 'Asunción de la Virgen');
        $addEmiliani(10, 12, 'Día de la Raza');
        $addEmiliani(11, 1, 'Todos los Santos');
        $addEmiliani(11, 11, 'Independencia de Cartagena');

        // 3. Festivos móviles calculados con base en el Domingo de Pascua (5 festivos)
        // Algoritmo gregoriano puro (Meeus/Jones/Butcher): 0 dependencias de la extensión ext-calendar en Docker Alpine
        $easter = $this->calculateEasterSunday($year);

        // Jueves Santo (Pascua - 3 días)
        $add($easter->copy()->subDays(3)->toDateString(), 'Jueves Santo');

        // Viernes Santo (Pascua - 2 días)
        $add($easter->copy()->subDays(2)->toDateString(), 'Viernes Santo');

        // Ascensión del Señor (Pascua + 43 días trasladado al siguiente lunes)
        $add($easter->copy()->addDays(43)->toDateString(), 'Ascensión del Señor');

        // Corpus Christi (Pascua + 64 días trasladado al siguiente lunes)
        $add($easter->copy()->addDays(64)->toDateString(), 'Corpus Christi');

        // Sagrado Corazón de Jesús (Pascua + 71 días trasladado al siguiente lunes)
        $add($easter->copy()->addDays(71)->toDateString(), 'Sagrado Corazón de Jesús');

        ksort($holidays);
        $this->holidaysCache[$year] = $holidays;

        return $holidays;
    }

    /**
     * Calcula la fecha exacta del Domingo de Pascua usando el algoritmo gregoriano
     * de Meeus/Jones/Butcher sin depender de la extensión PHP ext-calendar.
     */
    protected function calculateEasterSunday(int $year): Carbon
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return Carbon::createFromDate($year, $month, $day);
    }

    /**
     * Normaliza cualquier formato de fecha de entrada a una instancia de Carbon.
     */
    protected function toCarbon(CarbonInterface|string|DateTime $date): Carbon
    {
        if ($date instanceof Carbon) {
            return $date->copy();
        }

        if ($date instanceof DateTime) {
            return Carbon::instance($date);
        }

        return Carbon::parse($date);
    }
}
