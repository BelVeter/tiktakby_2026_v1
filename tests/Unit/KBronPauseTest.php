<?php

namespace Tests\Unit;

use bb\KBron;
use DateTime;
use PHPUnit\Framework\TestCase;

/**
 * Пауза между бронями карнавального костюма (KBron::$pause_time_h = 4 ч) — время на
 * приёмку и подготовку костюма. Свободные окна считает KBron::freePeriodsFromBrons():
 * их показывает форма брони на сайте и по ним же сервер проверяет бронь перед сохранением.
 *
 * Раньше пауза пропадала, когда граница соседней брони совпадала с часом работы офиса:
 * - чужая бронь возвращается к открытию (10:00) — новая выдача сразу в 10:00
 *   (инв. 702400: 22.12 10:00 → 23.12 10:00, следующая с 23.12 10:00, декабрь 2026);
 * - чужая бронь выдаётся к закрытию (19:00, в сб/вс 15:00) — возврат до самого закрытия
 *   (инв. 1751: возврат 21.12 16:00, следующая выдача 21.12 19:00).
 *
 * Админка (bb/kb_ajax_eng.php) считает окна с $all_controll = 0 — пауза там НЕ применяется
 * намеренно (решение владельца 01.12.2026: гибкость, но под контролем сотрудников).
 *
 * Декабрь 2026: 20-е — воскресенье, 21-е — понедельник, 26-е — суббота.
 */
class KBronPauseTest extends TestCase
{
    public function test_no_pickup_at_opening_right_after_bron_returned_at_opening(): void
    {
        $returnedAtOpening = $this->bron('2026-12-22 10:00:01', '2026-12-23 10:00:00');

        // Окно, которое строит checkIfInFreePeriodInvWithControll() для брони 23.12 → 24.12
        $free = KBron::freePeriodsFromBrons(702400, [$returnedAtOpening],
            new DateTime('2026-12-23 00:00:01'), new DateTime('2026-12-24 23:00:00'));

        $this->assertSame([['2026-12-23 14:00', '2026-12-24 19:00']], $this->format($free));
        $this->assertFalse($this->accepts($free, '2026-12-23 10:00', '2026-12-24 19:00'));
        $this->assertTrue($this->accepts($free, '2026-12-23 14:00', '2026-12-24 19:00'));
    }

    public function test_return_4h_before_next_pickup_at_weekday_closing(): void
    {
        $pickupAtClosing = $this->bron('2026-12-21 19:00:01', '2026-12-22 19:00:00');

        $free = KBron::freePeriodsFromBrons(1751, [$pickupAtClosing],
            new DateTime('2026-12-20 00:00:01'), new DateTime('2026-12-21 23:00:00'));

        $this->assertSame([['2026-12-20 10:00', '2026-12-21 15:00']], $this->format($free));
        $this->assertFalse($this->accepts($free, '2026-12-20 14:00', '2026-12-21 16:00'));
        $this->assertTrue($this->accepts($free, '2026-12-20 14:00', '2026-12-21 15:00'));
    }

    public function test_return_4h_before_next_pickup_at_weekend_closing(): void
    {
        $pickupAtSaturdayClosing = $this->bron('2026-12-26 15:00:01', '2026-12-27 15:00:00');

        $free = KBron::freePeriodsFromBrons(1, [$pickupAtSaturdayClosing],
            new DateTime('2026-12-24 00:00:01'), new DateTime('2026-12-26 23:00:00'));

        $this->assertSame([['2026-12-24 10:00', '2026-12-26 11:00']], $this->format($free));
    }

    public function test_pause_on_both_sides_between_two_brons(): void
    {
        $brons = [
            $this->bron('2026-12-21 10:00:01', '2026-12-22 10:00:00'),
            $this->bron('2026-12-24 19:00:01', '2026-12-25 19:00:00'),
        ];

        $free = KBron::freePeriodsFromBrons(1, $brons,
            new DateTime('2026-12-21 00:00:01'), new DateTime('2026-12-25 23:00:00'));

        $this->assertSame([['2026-12-22 14:00', '2026-12-24 15:00']], $this->format($free));
    }

    public function test_gap_shorter_than_two_pauses_gives_no_window(): void
    {
        // возврат 22.12 к 10:00, следующая выдача 22.12 в 19:00 — 9 ч; раньше это было окно 10:00–19:00
        $free = KBron::freePeriodsFromBrons(1, $this->narrowGapBrons(),
            new DateTime('2026-12-22 00:00:01'), new DateTime('2026-12-22 23:00:00'));

        $this->assertSame([], $this->format($free));
    }

    public function test_admin_without_control_ignores_pause(): void
    {
        $free = KBron::freePeriodsFromBrons(1, $this->narrowGapBrons(),
            new DateTime('2026-12-22 00:00:01'), new DateTime('2026-12-22 23:00:00'), 0);

        $this->assertSame([['2026-12-22 10:00', '2026-12-22 19:00']], $this->format($free));
    }

    public function test_bron_ending_midday_kept_its_pause(): void
    {
        $free = KBron::freePeriodsFromBrons(1, [$this->bron('2026-12-22 10:00:01', '2026-12-23 13:00:00')],
            new DateTime('2026-12-23 00:00:01'), new DateTime('2026-12-24 23:00:00'));

        $this->assertSame([['2026-12-23 17:00', '2026-12-24 19:00']], $this->format($free));
    }

    public function test_no_brons_window_is_whole_working_time(): void
    {
        $free = KBron::freePeriodsFromBrons(1, false,
            new DateTime('2026-12-22 00:00:01'), new DateTime('2026-12-24 23:00:00'));

        $this->assertSame([['2026-12-22 10:00', '2026-12-24 19:00']], $this->format($free));
    }

    /**
     * Возврат во второй половине дня + пауза переносит начало окна на утро следующего дня,
     * а конец запрошенного периода остаётся в текущем дне. DateTime::diff() без знака давал
     * «окно» наоборот (с 22.12 10:00 по 21.12 19:00). На сайте его отбрасывали isCrossingDate()
     * и isIncludePeriod(), но функция не должна возвращать перевёрнутые окна.
     */
    public function test_no_inverted_window_when_pause_pushes_start_past_end(): void
    {
        $weekday = KBron::freePeriodsFromBrons(1, [$this->bron('2026-12-20 10:00:01', '2026-12-21 16:00:00')],
            new DateTime('2026-12-20 00:00:01'), new DateTime('2026-12-21 23:00:00'));
        $saturday = KBron::freePeriodsFromBrons(1, [$this->bron('2026-12-25 10:00:01', '2026-12-26 15:00:00')],
            new DateTime('2026-12-25 00:00:01'), new DateTime('2026-12-26 23:00:00'));

        $this->assertSame([], $this->format($weekday));
        $this->assertSame([], $this->format($saturday));
    }

    /** Без броней, но рабочего времени в периоде меньше минимальной брони (сб: 10–15 = 5 ч < 6). */
    public function test_no_brons_and_too_short_period_gives_no_window(): void
    {
        $free = KBron::freePeriodsFromBrons(1, false,
            new DateTime('2026-12-26 00:00:01'), new DateTime('2026-12-26 23:00:00'));

        $this->assertSame([], $this->format($free));
    }

    private function narrowGapBrons(): array
    {
        return [
            $this->bron('2026-12-21 10:00:01', '2026-12-22 10:00:00'),
            $this->bron('2026-12-22 19:00:01', '2026-12-23 19:00:00'),
        ];
    }

    private function bron(string $from, string $to): KBron
    {
        $b = new KBron();
        $b->from_kb = new DateTime($from);
        $b->to_kb = new DateTime($to);
        return $b;
    }

    /** @param KBron[] $free */
    private function format(array $free): array
    {
        return array_map(function (KBron $fp) {
            return [$fp->from_kb->format('Y-m-d H:i'), $fp->to_kb->format('Y-m-d H:i')];
        }, $free);
    }

    /** Та же проверка, что делает сервер перед сохранением брони. */
    private function accepts(array $free, string $from, string $to): bool
    {
        foreach ($free as $fp) {
            if ($fp->isIncludePeriod(new DateTime($from), new DateTime($to))) return true;
        }
        return false;
    }
}
