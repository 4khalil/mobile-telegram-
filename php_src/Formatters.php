<?php
/**
 * Message formatters for Telegram bot replies, channel posts, and UI display.
 */

declare(strict_types=1);

const MAX_BOT_RESULTS = 12;
const TELEGRAM_MAX_MESSAGE_LEN = 3800;
const HIDDEN_DEFAULT_QUALITIES = ['', 'TFT / عادي'];

function should_show_quality(string $quality): bool
{
    return !in_array(trim($quality), HIDDEN_DEFAULT_QUALITIES, true);
}

function escape_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function format_price(int $price_dzd, string $currency = 'دج'): string
{
    $formatted = number_format($price_dzd, 0, '.', ',');
    return trim($formatted . ' ' . $currency);
}

function screen_display_name(array $item): string
{
    $combined = trim(($item['brand'] ?? '') . ' ' . ($item['model'] ?? ''));
    if ($combined !== '') {
        return $combined;
    }
    return trim((string)($item['display_name'] ?? $item['screen_name'] ?? ''));
}

function format_bot_search_reply(string $query, array $results, array $settings): string
{
    $safeQuery = escape_html(trim($query));
    $currency = (string)($settings['currency'] ?? 'دج');
    $contactPhone = (string)($settings['contact_phone'] ?? '');

    if (empty($results)) {
        $lines = [
            "🔍 <b>نتيجة البحث عن:</b> <code>{$safeQuery}</code>",
            '',
            '❌ عذراً، لم نجد شاشة مطابقة لهذا البحث في المخزون حالياً.',
            '💡 تأكد من كتابة اسم الموديل بشكل صحيح (مثال: <code>A52</code> أو <code>iPhone 13</code>).',
        ];
        if ($contactPhone !== '') {
            $safePhone = escape_html($contactPhone);
            $lines[] = "📞 للاستفسار أو الطلب الخاص: <b>{$safePhone}</b>";
        }
        return implode("\n", $lines);
    }

    $shown = array_slice($results, 0, MAX_BOT_RESULTS);
    $totalCount = count($results);
    $lines = [
        "🔍 <b>نتائج البحث عن:</b> <code>{$safeQuery}</code>",
        "تم العثور على <b>{$totalCount}</b> نتيجة:",
        '',
    ];

    foreach ($shown as $item) {
        $safeName = escape_html(screen_display_name($item));
        $quality = (string)($item['quality'] ?? '');
        $safeQuality = escape_html($quality);
        $priceStr = escape_html(format_price((int)$item['price_dzd'], $currency));
        $isAvailable = ((int)$item['quantity']) > 0;
        $statusLine = $isAvailable ? '✅ <b>متوفر</b>' : '❌ <b>غير متوفر حالياً</b>';

        $lines[] = "📱 <b>{$safeName}</b>";
        if (should_show_quality($quality)) {
            $lines[] = "   • الجودة: {$safeQuality}";
        }
        $lines[] = "   • السعر: <b>{$priceStr}</b>";
        $lines[] = "   • الحالة: {$statusLine}";
        $notes = (string)($item['notes'] ?? '');
        if ($notes !== '') {
            $lines[] = '   • ملاحظة: ' . escape_html($notes);
        }
        $lines[] = '';
    }

    if ($totalCount > MAX_BOT_RESULTS) {
        $lines[] = 'ℹ️ تم عرض أول ' . MAX_BOT_RESULTS . ' نتائج فقط. اكتب اسم الموديل بدقة أكثر لتضييق البحث.';
    }

    if ($contactPhone !== '') {
        $lines[] = '📞 للطلب أو الحجز: <b>' . escape_html($contactPhone) . '</b>';
    }

    return trim(implode("\n", $lines));
}

function format_single_screen_announcement(array $item, array $settings): string
{
    $safeShop = escape_html((string)($settings['shop_name'] ?? 'متجر شاشات الهواتف'));
    $safeName = escape_html(screen_display_name($item));
    $quality = (string)($item['quality'] ?? '');
    $safeQuality = escape_html($quality);
    $currency = (string)($settings['currency'] ?? 'دج');
    $priceStr = escape_html(format_price((int)$item['price_dzd'], $currency));
    $isAvailable = ((int)$item['quantity']) > 0;
    $status = $isAvailable ? '✅ متوفر الآن' : '❌ نفدت الكمية حالياً';

    $lines = [
        "🆕 <b>تحديث المخزون - {$safeShop}</b>",
        '',
        "📱 <b>{$safeName}</b>",
    ];
    if (should_show_quality($quality)) {
        $lines[] = "💎 الجودة: <b>{$safeQuality}</b>";
    }
    $lines[] = "💰 السعر: <b>{$priceStr}</b>";
    $lines[] = "📦 الحالة: {$status}";

    $notes = (string)($item['notes'] ?? '');
    if ($notes !== '') {
        $lines[] = '📝 ' . escape_html($notes);
    }
    $contactPhone = (string)($settings['contact_phone'] ?? '');
    if ($contactPhone !== '') {
        $lines[] = '';
        $lines[] = '📞 للطلب: <b>' . escape_html($contactPhone) . '</b>';
    }

    return implode("\n", $lines);
}

function format_channel_catalog_posts(array $items, array $settings, bool $onlyAvailable = true): array
{
    $filtered = $onlyAvailable
        ? array_values(array_filter($items, static fn(array $i): bool => ((int)$i['quantity']) > 0))
        : array_values($items);

    $safeShop = escape_html((string)($settings['shop_name'] ?? 'متجر شاشات الهواتف'));
    $currency = (string)($settings['currency'] ?? 'دج');
    $contactPhone = (string)($settings['contact_phone'] ?? '');

    if (empty($filtered)) {
        return [
            "📱 <b>قائمة شاشات الهواتف - {$safeShop}</b>\n\nلا توجد شاشات متوفرة للعرض حالياً.",
        ];
    }

    $grouped = [];
    foreach ($filtered as $item) {
        $brand = (string)$item['brand'];
        $grouped[$brand][] = $item;
    }
    uksort($grouped, static fn(string $a, string $b): int => strcasecmp($a, $b));

    $brandBlocks = [];
    foreach ($grouped as $brand => $brandItems) {
        $blockLines = ['🏷 <b>' . escape_html($brand) . '</b>'];
        foreach ($brandItems as $item) {
            $safeModel = escape_html((string)$item['model']);
            $quality = (string)($item['quality'] ?? '');
            $safeQuality = escape_html($quality);
            $priceStr = escape_html(format_price((int)$item['price_dzd'], $currency));
            $badge = ((int)$item['quantity']) > 0 ? '✅' : '❌';
            $qualityPart = should_show_quality($quality) ? " ({$safeQuality})" : '';
            $blockLines[] = "{$badge} {$safeModel}{$qualityPart} — <b>{$priceStr}</b>";
        }
        $brandBlocks[] = implode("\n", $blockLines);
    }

    $header = "📱 <b>قائمة أسعار شاشات الهواتف — {$safeShop}</b>\n\n";
    $footerLines = ['', '🔎 للبحث السريع عن أي شاشة ومعرفة توفرها، اضغط على زر البحث بالأسفل 👇'];
    if ($contactPhone !== '') {
        $footerLines[] = '📞 للطلب والاستفسار: <b>' . escape_html($contactPhone) . '</b>';
    }
    $footer = implode("\n", $footerLines);

    $posts = [];
    $current = $header;
    foreach ($brandBlocks as $block) {
        $addition = $block . "\n\n";
        if (mb_strlen($current, 'UTF-8') + mb_strlen($addition, 'UTF-8') + mb_strlen($footer, 'UTF-8') > TELEGRAM_MAX_MESSAGE_LEN && $current !== $header) {
            $posts[] = trim($current);
            $current = "📱 <b>تابع قائمة الأسعار — {$safeShop}</b>\n\n" . $addition;
        } else {
            $current .= $addition;
        }
    }

    $current = rtrim($current) . "\n" . $footer;
    $posts[] = trim($current);
    return $posts;
}

function format_new_arrivals_chunks(array $items, array $settings): array
{
    $safeShop = escape_html((string)($settings['shop_name'] ?? 'متجر شاشات الهواتف'));
    $currency = (string)($settings['currency'] ?? 'دج');
    $contactPhone = (string)($settings['contact_phone'] ?? '');

    $batches = [];
    $currentItems = [];
    $currentLines = [];
    $headerFirst = "🆕 <b>وصول شاشات جديدة — {$safeShop}</b>\n\n";
    $headerCont = "🆕 <b>تابع الشاشات الجديدة — {$safeShop}</b>\n\n";

    $buildFooter = static function (array $chunkItems) use ($contactPhone): string {
        $hasOrderable = false;
        foreach ($chunkItems as $it) {
            if (!empty($it['is_available']) && !empty($it['id'])) {
                $hasOrderable = true;
                break;
            }
        }
        $footerLines = [''];
        $footerLines[] = $hasOrderable
            ? '👇 اضغط على أي شاشة بالأسفل لطلبها مباشرة:'
            : '💬 أرسل اسم الشاشة هنا في البوت للبحث أو الطلب.';
        if ($contactPhone !== '') {
            $footerLines[] = '📞 للاستفسار: <b>' . escape_html($contactPhone) . '</b>';
        }
        return implode("\n", $footerLines);
    };

    $flushBatch = static function () use (&$batches, &$currentItems, &$currentLines, $headerFirst, $headerCont, $buildFooter): void {
        if (empty($currentItems)) {
            return;
        }
        $header = empty($batches) ? $headerFirst : $headerCont;
        $text = $header . implode("\n", $currentLines) . "\n" . $buildFooter($currentItems);
        $batches[] = ['text' => trim($text), 'items' => $currentItems];
        $currentItems = [];
        $currentLines = [];
    };

    foreach ($items as $item) {
        $safeName = escape_html(screen_display_name($item));
        if ($safeName === '') {
            continue;
        }
        $price = (int)($item['price_dzd'] ?? 0);
        $pricePart = $price > 0 ? ' — <b>' . escape_html(format_price($price, $currency)) . '</b>' : '';
        $quality = (string)($item['quality'] ?? '');
        $qualityPart = should_show_quality($quality) ? ' (' . escape_html($quality) . ')' : '';
        $line = "📱 <b>{$safeName}</b>{$qualityPart}{$pricePart}";

        $header = empty($batches) ? $headerFirst : $headerCont;
        $candidateItems = array_merge($currentItems, [$item]);
        $candidateLen = mb_strlen($header . implode("\n", array_merge($currentLines, [$line])) . "\n" . $buildFooter($candidateItems), 'UTF-8');

        if (!empty($currentItems) && (count($currentItems) >= MAX_BOT_RESULTS || $candidateLen > TELEGRAM_MAX_MESSAGE_LEN)) {
            $flushBatch();
        }

        $currentItems[] = $item;
        $currentLines[] = $line;
    }

    $flushBatch();
    return $batches;
}

function format_new_arrivals_post(array $items, array $settings): string
{
    $chunks = format_new_arrivals_chunks(array_slice($items, 0, MAX_BOT_RESULTS), $settings);
    return $chunks[0]['text'] ?? '';
}
