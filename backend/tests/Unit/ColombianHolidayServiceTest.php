<?php

namespace Tests\Unit;

use App\Services\ColombianHolidayService;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class ColombianHolidayServiceTest extends TestCase
{
    protected ColombianHolidayService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ColombianHolidayService();
    }

    public function test_it_identifies_fixed_colombian_holidays(): void
    {
        // 20 de Julio (Independencia)
        $this->assertTrue($this->service->isHoliday('2026-07-20'));
        $this->assertEquals('Día de la Independencia de Colombia', $this->service->getHolidayName('2026-07-20'));

        // 7 de Agosto (Batalla de Boyacá)
        $this->assertTrue($this->service->isHoliday('2026-08-07'));

        // 25 de Diciembre (Navidad)
        $this->assertTrue($this->service->isHoliday('2026-12-25'));
        $this->assertEquals('Navidad', $this->service->getHolidayName('2026-12-25'));

        // Un día normal no es festivo
        $this->assertFalse($this->service->isHoliday('2026-07-21'));
    }

    public function test_it_identifies_emiliani_transferred_holidays_in_2026(): void
    {
        // Todos los Santos: 1 de Noviembre de 2026 es Domingo -> se traslada al Lunes 2 de Noviembre
        $this->assertTrue($this->service->isHoliday('2026-11-02'));
        $this->assertEquals('Todos los Santos', $this->service->getHolidayName('2026-11-02'));

        // Independencia de Cartagena: 11 de Noviembre de 2026 es Miércoles -> se traslada al Lunes 16 de Noviembre
        $this->assertTrue($this->service->isHoliday('2026-11-16'));
        $this->assertEquals('Independencia de Cartagena', $this->service->getHolidayName('2026-11-16'));
    }

    public function test_it_calculates_next_business_day_when_monday_is_not_holiday(): void
    {
        // Sábado 24 de Octubre de 2026 -> Domingo 25 no es hábil -> Lunes 26 es hábil (no es festivo)
        $saturday = Carbon::parse('2026-10-24');
        $nextBusinessDay = $this->service->getNextBusinessDay($saturday);

        $this->assertEquals('2026-10-26', $nextBusinessDay->toDateString());
        $this->assertTrue($nextBusinessDay->isMonday());
    }

    public function test_it_calculates_next_business_day_when_monday_is_holiday(): void
    {
        // Sábado 31 de Octubre de 2026:
        // Domingo 1 de Noviembre: fin de semana
        // Lunes 2 de Noviembre: Festivo (Todos los Santos)
        // -> Debe saltar al Martes 3 de Noviembre
        $saturday = Carbon::parse('2026-10-31');
        $nextBusinessDay = $this->service->getNextBusinessDay($saturday);

        $this->assertEquals('2026-11-03', $nextBusinessDay->toDateString());
        $this->assertTrue($nextBusinessDay->isTuesday());
    }

    public function test_it_calculates_next_business_day_for_cartagena_holiday_weekend(): void
    {
        // Sábado 14 de Noviembre de 2026:
        // Domingo 15 de Noviembre: fin de semana
        // Lunes 16 de Noviembre: Festivo (Independencia de Cartagena)
        // -> Debe saltar al Martes 17 de Noviembre
        $saturday = Carbon::parse('2026-11-14');
        $nextBusinessDay = $this->service->getNextBusinessDay($saturday);

        $this->assertEquals('2026-11-17', $nextBusinessDay->toDateString());
        $this->assertTrue($nextBusinessDay->isTuesday());
    }

    public function test_it_has_exact_18_holidays_in_colombia_per_year(): void
    {
        $holidays2026 = $this->service->getHolidaysForYear(2026);
        $this->assertCount(18, $holidays2026);

        $holidays2027 = $this->service->getHolidaysForYear(2027);
        $this->assertCount(18, $holidays2027);
    }
}
