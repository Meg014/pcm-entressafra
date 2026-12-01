<?php
declare(strict_types=1);
namespace App\Test\TestCase\Service;

use App\Service\{CurvaSemanal,ProgramacaoAutomatica};
use PHPUnit\Framework\TestCase;

class ProgramacaoAutomaticaTest extends TestCase
{
    private function calendar(string $start,string $end,array $days=[1,2,3,4,5,6,7],array $excluded=[]): array
    {
        return ProgramacaoAutomatica::calendar($start,$end,['id'=>1,'data_inicio'=>$start,'data_fim'=>$end,'inicio_confirmado'=>true,'dias_semana'=>json_encode($days),'dias_excluidos'=>json_encode($excluded)]);
    }
    public function testHistoricalKnotsBoundsMonotonicityAndInternalPrecision(): void
    {
        foreach(ProgramacaoAutomatica::MODEL as $i=>$value)$this->assertEqualsWithDelta($value,ProgramacaoAutomatica::interpolate($i/17),1e-10);
        $previous=0.;
        for($i=0;$i<=1000;$i++){$value=ProgramacaoAutomatica::interpolate($i/1000);$this->assertGreaterThanOrEqual($previous,$value);$this->assertLessThanOrEqual(100,$value);$previous=$value;}
        $this->assertSame(0.,ProgramacaoAutomatica::interpolate(-1));$this->assertSame(100.,ProgramacaoAutomatica::interpolate(2));
        $value=ProgramacaoAutomatica::interpolate(0.123456789);$this->assertNotEquals(round($value,4),$value);
        $this->expectException(\DomainException::class);ProgramacaoAutomatica::interpolate(NAN);
    }
    public function testShortLongAndPartialWeeksUseCalendarProgressRatherThanCopyingSeventeenValues(): void
    {
        foreach([['2026-10-20','2026-10-26'],['2026-07-01','2027-02-02'],['2026-10-14','2026-11-02']] as [$start,$end]){
            $calendar=$this->calendar($start,$end);$points=[];
            foreach(CurvaSemanal::weeks($start,$end) as $week)$points[]=ProgramacaoAutomatica::position($calendar,$week['fim'])['programado'];
            $this->assertSame(100.,$points[count($points)-1]);
            $sorted=$points;sort($sorted);$this->assertSame($points,$sorted);
            $curve=ProgramacaoAutomatica::curve($calendar,$start,$end);$this->assertSame(0.,$curve[0]['programado']);$this->assertSame(100.,$curve[count($curve)-1]['programado']);
            $this->assertSame($end.'T23:59:59',$curve[count($curve)-1]['data']);
        }
        $partial=$this->calendar('2026-10-14','2026-11-02');
        $this->assertEqualsWithDelta(ProgramacaoAutomatica::interpolate(6/20),ProgramacaoAutomatica::position($partial,'2026-10-19')['programado'],1e-12);
    }
    public function testDaysExceptionsAndUnrestrictedCalendarHaveConsistentIndicators(): void
    {
        $calendar=$this->calendar('2026-10-19','2026-11-01',[1,2,3,4,5],['2026-10-23']);
        $this->assertSame(9,$calendar['total']);$position=ProgramacaoAutomatica::position($calendar,'2026-10-26');
        $this->assertSame(5,$position['decorridos']);$this->assertSame(4,$position['restantes']);
        $this->assertSame(100.,ProgramacaoAutomatica::position($calendar,'2026-11-01')['programado']);
        $this->assertSame(0.,ProgramacaoAutomatica::position($calendar,'2026-10-18')['programado']);
        $curve=array_column(ProgramacaoAutomatica::curve($calendar,'2026-10-19','2026-11-01'),'programado','referencia');
        $this->assertSame($curve['2026-10-22'],$curve['2026-10-23']);$this->assertSame($curve['2026-10-23'],$curve['2026-10-24']);$this->assertSame($curve['2026-10-24'],$curve['2026-10-25']);
        $continuous=ProgramacaoAutomatica::calendar('2026-10-19','2026-11-01',['data_inicio'=>'2026-10-19','data_fim'=>'2026-11-01','inicio_confirmado'=>true,'dias_semana'=>null]);
        $this->assertSame(14,$continuous['total']);$this->assertStringContainsString('contínuo',$continuous['regra']);
    }
    public function testSectorEndsBeforeSeasonAndInputsAreNotModified(): void
    {
        $stored=['data_inicio'=>'2026-10-20','data_fim'=>'2026-10-26','inicio_confirmado'=>true,'dias_semana'=>'[1,2,3,4,5]','dias_excluidos'=>'[]'];$before=$stored;
        $calendar=ProgramacaoAutomatica::calendar('2026-10-14','2026-11-02',$stored);
        $this->assertSame(5,$calendar['total']);$this->assertSame($before,$stored);$this->assertCount(1,$calendar['warnings']);
        $this->assertSame(100.,ProgramacaoAutomatica::position($calendar,'2026-10-26')['programado']);
        $this->assertSame(100.,ProgramacaoAutomatica::position($calendar,'2026-11-02')['programado']);
    }
    public function testMissingCalendarAndNoOperationalDaysAreNotInvented(): void
    {
        $missing=ProgramacaoAutomatica::calendar('2026-10-20','2026-10-26',null);
        $this->assertFalse($missing['configurado']);$this->assertNull(ProgramacaoAutomatica::position($missing,'2026-10-26')['programado']);
        $empty=$this->calendar('2026-10-24','2026-10-25',[1,2,3,4,5]);$this->assertFalse($empty['configurado']);$this->assertSame([],ProgramacaoAutomatica::curve($empty,'2026-10-24','2026-10-25'));
    }
    public static function weeklyMeasurements(): array
    {
        return [
            'aceleração' => [[10, 11, 13, 16, 20], 23.],
            'desaceleração gradual' => [[10, 14, 17, 19, 20], 22.],
            'avanço seguido de percentuais repetidos' => [[1, 10, 10, 10, 10], 19.],
            'queda no histórico' => [[20, 18, 15, 13, 10], 10.],
            'poucos dados' => [[9], null],
            'conclusão' => [[100], 100.],
            'avanço recente de 0,43' => [[7.69, 7.89, 8.29, 9.09, 9.52], 10.063333333],
            'Caldeiraria conforme percentuais exibidos' => [[3, 6, 8, 9, 9, 10], 11.166666667],
            'Caldeiraria mantém precisão decimal' => [[3.2, 5.7, 7.8, 8.8, 9.09, 9.52], 10.093333333],
            'Caldeiraria ilustrativa com avanço recente até 12%' => [[0, 0, 0, 0, 3, 7, 12], 15.25],
            'ritmo moderado' => [[10, 10.5, 11, 11.5, 12], 12.5],
            'ritmo acelerado' => [[10, 12, 15, 20, 27], 32.],
            'uma semana lenta em histórico longo' => [[10, 12, 14, 16, 18, 20, 20.1], 21.466666667],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('weeklyMeasurements')]
    public function testForecastFromLastActual(array $values, ?float $expected): void
    {
        $points = [];
        $date = new \DateTimeImmutable('2026-10-26');
        foreach ([...$values, null] as $value) {
            $points[] = ['referencia'=>$date->format('Y-m-d'), 'programado'=>5., 'realizado'=>$value, 'tendencia'=>null];
            $date = $date->modify('+7 days');
        }
        $forecast = CurvaSemanal::trend($points);
        $this->assertSame(array_column($points,'realizado'), array_column($forecast,'realizado'));
        $this->assertSame(array_column($points,'programado'), array_column($forecast,'programado'));
        foreach (array_slice($forecast, 0, count($values)-1) as $point) {
            $this->assertNull($point['tendencia']);
        }
        if ($expected === null) {
            $this->assertNull(end($forecast)['tendencia']);
        } else {
            $this->assertSame((float)end($values), $forecast[count($values)-1]['tendencia']);
            $this->assertEqualsWithDelta($expected, end($forecast)['tendencia'], 0.000001);
        }
    }

    public function testMixedPeriodLengthsUseOperationalDaysAndExcludeShutdown(): void
    {
        $calendar = $this->calendar('2026-12-01', '2027-01-11', [1,2,3,4,5], ['2027-01-01']);
        $points = [];
        foreach (['2026-12-01'=>1, '2026-12-16'=>12, '2026-12-31'=>34, '2027-01-04'=>37,
                  '2027-01-10'=>null, '2027-01-11'=>null] as $date=>$value) {
            $points[] = ['fim'=>$date, 'realizado'=>$value, 'tendencia'=>null];
        }
        // Rates of 1, 2 and 3 points per operating day. The weekend adds no progress.
        $forecast = CurvaSemanal::forecast($points, null, $calendar)['points'];
        $this->assertSame([null, null, null, 37., 45., 47.], array_column($forecast, 'tendencia'));
    }

    public function testForecastStopsAtCompletion(): void
    {
        $points=[];foreach([['2026-09-29',10],['2026-10-06',20],['2026-10-13',40],['2026-10-20',70],['2026-10-27',null],['2026-11-03',null]] as [$reference,$value])$points[]=['referencia'=>$reference,'realizado'=>$value,'tendencia'=>null];
        $trend=CurvaSemanal::trend($points);$this->assertSame(90.,$trend[4]['tendencia']);$this->assertSame(100.,$trend[5]['tendencia']);$this->assertNull($trend[4]['realizado']);
        $this->assertSame(array_slice($points,0,1),CurvaSemanal::trend(array_slice($points,0,1)));
        $falling=$points;foreach([60,50,30,10] as $i=>$value)$falling[$i]['realizado']=$value;
        $this->assertSame(10.,CurvaSemanal::trend($falling)[4]['tendencia']);
    }

    public function testCompletionDateUsesTheEstimatedSpeedAfterFourIntervals(): void
    {
        $points = [];
        $date = new \DateTimeImmutable('2026-10-26');
        foreach ([20, 22, 25, 29, 34, null] as $value) {
            $points[] = ['referencia'=>$date->format('Y-m-d'), 'realizado'=>$value, 'tendencia'=>null];
            $date = $date->modify('+7 days');
        }

        $forecast = CurvaSemanal::forecast($points);

        $this->assertSame(34., $forecast['points'][4]['tendencia']);
        $this->assertSame(38., $forecast['points'][5]['tendencia']);
        $this->assertSame('2027-03-19', $forecast['conclusao_estimada']);
        $this->assertSame(array_column($points, 'realizado'), array_column($forecast['points'], 'realizado'));
    }
}
