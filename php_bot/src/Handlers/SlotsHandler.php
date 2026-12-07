<?php
declare(strict_types=1);

namespace PostAssist\Handlers;

use PostAssist\Ctx;
use PostAssist\Html;
use PostAssist\Keyboards;
use PostAssist\Services\Slots;

/**
 * 🕘 Navbat soatlari: kanal uchun kunlik chiqish soatlarini sozlash (ch:sl, ch:sl:<id>, ch:slp:<id>:<preset>, holat ch_slots).
 */
final class SlotsHandler
{
    public const PRESETS = ['1' => [540, 780, 1140], '2' => [600, 1080], '3' => [480, 720, 960, 1200], '0' => []];

    public static function pick(Ctx $ctx): void
    {
        $list = $ctx->app->channels->listFor($ctx->ownerId());
        if (!$list) {
            $ctx->reply($ctx->t('ch_list_empty'), Keyboards::nav($ctx->lang, 'ch:list'));
            return;
        }
        if (count($list) === 1) {
            self::ask($ctx, (int) $list[0]['id']);
            return;
        }
        $rows = [];
        foreach ($list as $c) {
            $mins = Slots::decode($c['slots'] ?? null);
            $rows[] = [Keyboards::btn('🕘 ' . mb_substr((string) ($c['title'] ?: $c['channel_id']), 0, 28) . ($mins ? ' (' . count($mins) . ')' : ''), 'ch:sl:' . (int) $c['id'])];
        }
        $rows[] = [Keyboards::btn($ctx->t('btn_back'), 'ch:list')];
        $ctx->reply($ctx->t('sl_pick'), Keyboards::inline($rows));
    }

    public static function ask(Ctx $ctx, int $id): void
    {
        if (!$ctx->can('create')) {
            $ctx->replyMenu($ctx->t('team_no_perm'));
            return;
        }
        $ch = $ctx->app->channels->getOwned($ctx->ownerId(), $id);
        if ($ch === null) {
            return;
        }
        $mins = Slots::decode($ch['slots'] ?? null);
        // post yozish o'rtasida kelgan bo'lsa, qoralama yo'qolmasin: saqlangach shu postni navbatga qo'yamiz
        $cur = $ctx->state();
        $back = null;
        if ($cur !== null && !empty($cur['data']['draft']) && strpos((string) $cur['state'], 'post_') === 0) {
            $back = ['state' => $cur['state'], 'data' => $cur['data']];
        } elseif ($cur !== null && $cur['state'] === 'ch_slots' && !empty($cur['data']['back'])) {
            $back = $cur['data']['back'];
        }
        $ctx->app->states->set($ctx->userId, 'ch_slots', ['id' => $id] + ($back !== null ? ['back' => $back] : []));
        $ctx->reply($ctx->t('sl_ask', [
            'channel' => Html::e((string) ($ch['title'] ?: $ch['channel_id'])),
            'now' => $mins ? Slots::label($mins) : $ctx->t('sl_none_short'),
            'tz' => Html::e($ctx->tzName()),
        ]), Keyboards::inline([
            [Keyboards::btn('09 · 13 · 19', 'ch:slp:' . $id . ':1'), Keyboards::btn('10 · 18', 'ch:slp:' . $id . ':2')],
            [Keyboards::btn('08 · 12 · 16 · 20', 'ch:slp:' . $id . ':3'), Keyboards::btn($ctx->t('btn_sl_clear'), 'ch:slp:' . $id . ':0')],
            [Keyboards::btn($ctx->t('btn_back'), $back !== null ? 'ch:slb' : 'ch:list')],
        ]));
    }

    /** «Orqaga» post yozish o'rtasidan kelganda: qoralamani tiklab, vaqt tanlashga qaytaradi. */
    public static function backToPost(Ctx $ctx): void
    {
        $cur = $ctx->state();
        $back = $cur !== null && $cur['state'] === 'ch_slots' ? ($cur['data']['back'] ?? null) : null;
        if ($back === null) {
            ChannelHandler::show($ctx);
            return;
        }
        $ctx->app->states->set($ctx->userId, (string) $back['state'], (array) $back['data']);
        $ctx->reply($ctx->t('time_ask', ['tz' => Html::e($ctx->tzName())]), Keyboards::times($ctx->lang));
    }

    public static function preset(Ctx $ctx, int $id, string $code): void
    {
        if (isset(self::PRESETS[$code])) {
            self::save($ctx, $id, self::PRESETS[$code]);
        }
    }

    public static function input(Ctx $ctx, array $state): void
    {
        $mins = Slots::parse((string) ($ctx->message['text'] ?? ''));
        if ($mins === null) {
            $ctx->reply($ctx->t('sl_bad', ['max' => Slots::MAX]));
            return;
        }
        self::save($ctx, (int) ($state['data']['id'] ?? 0), $mins);
    }

    private static function save(Ctx $ctx, int $id, array $mins): void
    {
        if (!$ctx->can('create')) {
            $ctx->replyMenu($ctx->t('team_no_perm'));
            return;
        }
        $ch = $ctx->app->channels->getOwned($ctx->ownerId(), $id);
        if ($ch === null) {
            $ctx->app->states->clear($ctx->userId);
            return;
        }
        $ctx->app->channels->setSlots((int) $ch['id'], Slots::encode($mins));
        $cur = $ctx->state();
        $back = $cur !== null && $cur['state'] === 'ch_slots' ? ($cur['data']['back'] ?? null) : null;
        $ctx->app->states->clear($ctx->userId);
        $title = Html::e((string) ($ch['title'] ?: $ch['channel_id']));
        $ctx->reply($mins ? $ctx->t('sl_saved', ['channel' => $title, 'slots' => Slots::label($mins)]) : $ctx->t('sl_cleared', ['channel' => $title]),
            $back !== null ? null : Keyboards::nav($ctx->lang, 'ch:list'));
        if ($back !== null) {
            $ctx->app->states->set($ctx->userId, (string) $back['state'], (array) $back['data']);
            if ($mins) {
                PostHandler::quickTime($ctx, 'slot'); // kutilgan post darhol keyingi bo'sh soatga
            } else {
                $ctx->reply($ctx->t('time_ask', ['tz' => Html::e($ctx->tzName())]), Keyboards::times($ctx->lang));
            }
        }
    }
}
