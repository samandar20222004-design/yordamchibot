<?php
// PHP 54 audit: kutilmagan xato, eskirgan tugma, bosh menyu (tahrir), reaksiya preview, Mini App buzilgan so'rov, tariflar ekrani.
declare(strict_types=1);

use PostAssist\Telegram;

T::section('PHP 54 audit');
$AU = 7801;
$text($AU, '/start');
// 1) handler ichida kutilmagan xato: foydalanuvchi jim qolmaydi
$realTg = $app->tg;
$boom = 0;
$app->tg = new Telegram('x', 'https://x', static function (string $m, array $p) use ($fake, &$boom): array {
    if ($m === 'sendMessage' && $boom++ === 0) {
        throw new RuntimeException('sinov xatosi');
    }
    return $fake($m, $p);
});
$fake->reset();
$router->handle(['update_id' => $upd++, 'message' => ['message_id' => 9, 'from' => $from($AU), 'chat' => ['id' => $AU, 'type' => 'private'], 'date' => 0, 'text' => '/help']]);
$app->tg = $realTg;
T::check('kutilmagan xato: «xatolik yuz berdi» + bosh menyu tugmasi (bot qotmaydi)', strpos($fake->lastText(), 'kutilmagan xatolik') !== false
    && strpos(json_encode($fake->of('sendMessage')[0]['reply_markup'] ?? ''), 'm:home') !== false);
// guruhdagi xato — guruhga hech narsa yozilmaydi
$fake->reset();
$app->tg = new Telegram('x', 'https://x', static function (string $m, array $p) use ($fake): array {
    $fake($m, $p);
    throw new RuntimeException('x');
});
$router->handle(['update_id' => $upd++, 'callback_query' => ['id' => 'q1', 'from' => $from($AU), 'data' => 'm:home', 'message' => ['message_id' => 1, 'chat' => ['id' => -100123, 'type' => 'supergroup'], 'text' => 'a']]]);
$app->tg = $realTg;
T::eq('guruhdagi xato: guruhga xabar yo\'q', count($fake->of('sendMessage')), 0);

// 2) eskirgan tugma
$press($AU, 'eski:tugma:1');
T::check('eskirgan tugma: izoh + bosh menyu', strpos($fake->lastText(), 'eskirgan') !== false);

// 3) bosh menyu: yangi xabar emas, tahrir; admin tugmasi faqat adminga
$press($AU, 'm:home');
$homeKb = json_encode($fake->of('editMessageText')[0]['reply_markup'] ?? '');
T::check('bosh menyu tahrir orqali, bo\'limlar inline', count($fake->of('sendMessage')) === 0 && strpos($homeKb, 'ch:list') !== false && strpos($homeKb, 'q:list') !== false
    && strpos($homeKb, 'a:stats') === false);
$press($ADMIN, 'm:home');
T::check('admin bosh menyusida «Admin panel»', strpos(json_encode($fake->of('editMessageText')[0]['reply_markup'] ?? ''), 'a:stats') !== false);
$press($AU, 'a:stats');
T::eq('oddiy foydalanuvchi a:stats bossa — hech narsa', count($fake->of('sendMessage', 'editMessageText')), 0);
T::check('Orqaga/Bosh menyu matni', PostAssist\I18n::t('btn_back', 'uz') === '⬅️ Orqaga' && PostAssist\I18n::t('btn_home', 'uz') === '🏠 Bosh menyu');

// 4) preview'dagi reaksiya tugmasi
$fake->reset();
$router->handle(['update_id' => $upd++, 'callback_query' => ['id' => 'rxp', 'from' => $from($AU), 'data' => 'rx:0', 'message' => ['message_id' => 5, 'chat' => ['id' => $AU, 'type' => 'private'], 'text' => 'p']]]);
T::check('preview reaksiyasi: «kanalda ishlaydi» izohi', strpos((string) ($fake->of('answerCallbackQuery')[0]['text'] ?? ''), 'kanalda') !== false);

// 5) Mini App: matn o'rniga massiv — ogohlantirishsiz
$warn = [];
set_error_handler(static function ($no, $str) use (&$warn) {
    $warn[] = $str;
    return true;
});
$initAU = $mkInitU(['id' => $AU, 'first_name' => 'A', 'language_code' => 'uz'], $clock->getTimestamp() - 30, $cfgU->str('bot_token'));
foreach (['tz_search', 'market', 'market_send', 'template_save', 'post_create'] as $act) {
    PostAssist\Handlers\MiniAppApi::handle($appU, $act, ['q' => ['x'], 'text' => ['y' => 1], 'name' => [], 'country' => [1], 'reactions' => [[]]], $initAU);
}
restore_error_handler();
T::eq('Mini App: buzilgan (massiv) maydonlar — PHP ogohlantirishi yo\'q', $warn, []);

// 6) tariflar ekrani
$text($AU, '/plans');
$pl = $fake->lastText();
$plKb = json_encode($fake->of('sendMessage')[0]['reply_markup'] ?? '', JSON_UNESCAPED_UNICODE);
T::check('tariflar: eng ommabop 🔥, chegirma belgisi, oylik narx, CTA va navigatsiya', strpos($pl, 'eng ommabop') !== false && strpos($pl, '🏷') !== false
    && strpos($pl, '195⭐') !== false && strpos($plKb, 'pl:t:pro') !== false && strpos($plKb, 'pl:t:ultra') !== false && strpos($plKb, 'm:home') !== false
    && strpos($plKb, 'set:show') !== false);
$press($AU, 'pl:t:pro');
T::check('muddatlar: tugmada −% va «eng foydali»', strpos($fake->lastText(), 'eng foydali') !== false && strpos(json_encode($fake->of('editMessageText')[0]['reply_markup'] ?? '', JSON_UNESCAPED_UNICODE), '−') !== false);
foreach (['uz', 'ru', 'en'] as $lg) {
    $s = PostAssist\I18n::t('plans_title', $lg);
    T::check("plans_title ({$lg}): barcha o'rinbosarlar", strpos($s, '{pro_price}') !== false && strpos($s, '{badge}') !== false && strpos($s, '{ultra_ai}') !== false);
}
