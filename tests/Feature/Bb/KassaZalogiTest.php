<?php

namespace Tests\Feature\Bb;

use bb\classes\Collateral;
use bb\Db;
use bb\Kassa;
use DateTime;
use Tests\TestCase;

/**
 * Залоги за карнавальные костюмы в кассе на странице сделок (bb/rda.php).
 *
 * Залоги лежат отдельно от кассы и в выручку/остаток не входят (таблица
 * `collateral`: «Выдать» в сканере пишет сумму, «Возврат» — return_time).
 * Под таблицей кассы показываются строка «Залоги» (на руках на конец дня,
 * принято/возвращено за день) и «Итого с залогами» — для пересчёта наличных.
 *
 * Talks to the real MySQL instance (bb\Db ignores Laravel's test database
 * config). Every test runs inside a transaction that is rolled back.
 */
class KassaZalogiTest extends TestCase
{
    /** Офисы-песочницы: в `collateral.place` реально встречаются только 1 и 2. */
    private const PLACE = 97;
    private const OTHER_PLACE = 96;

    protected function setUp(): void
    {
        parent::setUp();
        Db::startTransaction();
    }

    protected function tearDown(): void
    {
        Db::rollBackTransaction();
        parent::tearDown();
    }

    private function addZalog(float $amount, string $taken, ?string $returned, int $place = self::PLACE): void
    {
        $cr = (new DateTime($taken))->getTimestamp();
        $ret = $returned === null ? 'NULL' : ($returned === '0' ? '0' : (new DateTime($returned))->getTimestamp());

        $ok = Db::getInstance()->getConnection()->query(
            "INSERT INTO collateral SET deal_id=0, br_id=0, amount='$amount', info='phpunit',
             cr_who_id=0, cr_time=$cr, return_time=$ret, place=$place, acc_date='" . substr($taken, 0, 10) . "'"
        );
        $this->assertTrue($ok, 'Не удалось вставить тестовый залог');
    }

    /** Песочница на 10.03.2026: на руках к концу дня 100 руб., за день принято 60, возвращено 50. */
    private function seedDay(): void
    {
        $this->addZalog(40, '2026-03-09 12:00:00', '2026-03-10 12:00:00'); // вернули в этот день
        $this->addZalog(50, '2026-03-09 12:00:00', '2026-03-11 12:00:00'); // вернут на следующий день — на руках
        $this->addZalog(30, '2026-03-10 15:00:00', null);                  // не вернули (NULL)
        $this->addZalog(20, '2026-03-10 16:00:00', '0');                   // не вернули (0 после «отменить возврат»)
        $this->addZalog(10, '2026-03-10 00:00:00', '2026-03-10 23:59:59'); // приняли и вернули в тот же день, на границах суток
        $this->addZalog(70, '2026-03-11 10:00:00', null);                  // приняли уже после этого дня
        $this->addZalog(15, '2026-03-10 11:00:00', null, self::OTHER_PLACE); // другой офис
    }

    public function test_on_hand_at_end_of_day_counts_only_deposits_held_at_that_moment(): void
    {
        $this->seedDay();

        $this->assertSame(100.0, Collateral::getOnHandAtEndOfDay(new DateTime('2026-03-10'), self::PLACE));
    }

    public function test_paid_in_and_out_for_the_day_include_both_day_boundaries(): void
    {
        $this->seedDay();
        $day = new DateTime('2026-03-10');

        $this->assertSame(60.0, Collateral::getPaidInAmount($day, self::PLACE));
        $this->assertSame(50.0, Collateral::getPaidOutAmount($day, self::PLACE));
    }

    public function test_kassa_loads_deposits_of_its_office_and_date(): void
    {
        $this->seedDay();

        $kassa = new Kassa();
        $kassa->acc_date = strtotime('2026-03-10');
        $kassa->office = (string) self::PLACE;
        $kassa->loadZalogi();

        $this->assertSame(['on_hand' => 100.0, 'in' => 60.0, 'out' => 50.0], $kassa->zalogi);
    }

    public function test_kassa_table_shows_deposits_and_total_with_deposits(): void
    {
        $kassa = new Kassa();
        $kassa->acc_date = strtotime('2026-03-10'); // прошлый день — без формы «сохранить остаток»
        $kassa->office = '1';
        $kassa->ostatok_start = ['k1' => 183.54, 'k2' => 1370.31];
        $kassa->sales = ['k1' => 0, 'k2' => 80, 'card' => 345.40, 'bank' => 0];
        $kassa->doh_rash = ['k1' => 0, 'k2' => -75];
        $kassa->ostatok_end = ['k1' => 183.54, 'k2' => 1375.31];
        $kassa->zalogi = ['on_hand' => 100.0, 'in' => 100.0, 'out' => 0.0];

        $html = $kassa->PrintKassaTable();

        //                  label                                  К1        К2          карты счёт курьер ИТОГО
        $this->assertSame(['Залоги (за день +100.00 / −0.00)',    '—',      '100.00',   '—', '—', '—', '100.00'],
            $this->rowCells($html, 'Залоги'));
        $this->assertSame(['Итого с залогами',                    '183.54', '1 475.31', '—', '—', '—', '1 658.85'],
            $this->rowCells($html, 'Итого с залогами'));
        // залоги не подмешиваются в выручку и сохраняемый остаток кассы
        $this->assertSame(['Остаток, конец дня',                  '183.54', '1 375.31', '—', '—', '—', '1 558.85'],
            $this->rowCells($html, 'Остаток, конец дня'));
        $this->assertSame('425.40', $this->rowCells($html, 'Выручка')[6]);
    }

    /** Текст ячеек строки таблицы кассы, у которой первая ячейка начинается с $label. */
    private function rowCells(string $html, string $label): array
    {
        preg_match_all('~<tr[^>]*>(.*?)</tr>~su', $html, $rows);
        foreach ($rows[1] as $row) {
            preg_match_all('~<td[^>]*>(.*?)</td>~su', $row, $m);
            $texts = array_map(
                fn ($c) => trim(preg_replace('~\s+~u', ' ', html_entity_decode(strip_tags($c)))),
                $m[1]
            );
            if ($texts && mb_strpos($texts[0], $label) === 0) {
                return $texts;
            }
        }
        $this->fail("Нет строки «{$label}» в таблице кассы");

        return [];
    }
}
