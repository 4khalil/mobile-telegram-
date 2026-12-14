<?php
/**
 * Telegram Bot & Channel Publisher service in PHP (supports polling worker and channel/broadcast actions).
 */

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Formatters.php';

const CANCEL_ORDER_TEXT = '❌ إلغاء الطلب';
const SKIP_ADDRESS_TEXT = 'تخطي العنوان ⏭';
const RECONNECT_DELAY_SECONDS = 60;

class TelegramApiException extends RuntimeException
{
}

class TelegramService
{
    private InventoryDatabase $db;
    /** @var callable|null */
    private $httpTransport;

    public function __construct(InventoryDatabase $db, ?callable $httpTransport = null)
    {
        $this->db = $db;
        $this->httpTransport = $httpTransport;
    }

    public function apiRequest(string $token, string $method, array $params = [], int $timeout = 20): array
    {
        if ($this->httpTransport !== null) {
            return ($this->httpTransport)($token, $method, $params, $timeout);
        }

        if (!function_exists('curl_init')) {
            throw new TelegramApiException('إضافة PHP cURL غير مفعلة في الخادم.');
        }

        $url = "https://api.telegram.org/bot{$token}/{$method}";
        $ch = curl_init($url);
        if ($ch === false) {
            throw new TelegramApiException('تعذر تهيئة اتصال cURL.');
        }

        $payload = json_encode($params, JSON_UNESCAPED_UNICODE);
        $curlOpts = [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
            CURLOPT_POSTFIELDS => $payload === false ? '{}' : $payload,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
        ];
        if ((string)ini_get('curl.cainfo') === '') {
            $bundledCa = __DIR__ . '/cacert.pem';
            if (is_file($bundledCa)) {
                $curlOpts[CURLOPT_CAINFO] = $bundledCa;
            }
        }
        curl_setopt_array($ch, $curlOpts);

        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            throw new TelegramApiException("خطأ في الاتصال بتيليقرام: {$curlErr}");
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new TelegramApiException("استجابة غير صالحة من تيليقرام (HTTP {$httpCode}).");
        }
        if (empty($decoded['ok'])) {
            $desc = (string)($decoded['description'] ?? 'خطأ غير معروف من تيليقرام');
            throw new TelegramApiException($desc);
        }

        return $decoded;
    }

    public static function buildChannelKeyboard(string $botUsername): ?array
    {
        $clean = ltrim(trim($botUsername), '@');
        if ($clean === '') {
            return null;
        }
        return [
            'inline_keyboard' => [
                [
                    [
                        'text' => '🔍 ابحث عن شاشة الآن (تأكد من التوفر والسعر)',
                        'url' => "https://t.me/{$clean}?start=from_channel",
                    ],
                ],
            ],
        ];
    }

    public static function buildBrandsKeyboard(array $brands): ?array
    {
        if (empty($brands)) {
            return null;
        }
        $rows = [];
        $row = [];
        foreach (array_slice($brands, 0, 20) as $brand) {
            $row[] = [
                'text' => "📱 {$brand}",
                'callback_data' => "brand:{$brand}",
            ];
            if (count($row) === 2) {
                $rows[] = $row;
                $row = [];
            }
        }
        if (!empty($row)) {
            $rows[] = $row;
        }
        return ['inline_keyboard' => $rows];
    }

    public static function buildSingleScreenChannelKeyboard(
        string $botUsername,
        ?int $screenId,
        bool $isAvailable = true
    ): ?array {
        $clean = ltrim(trim($botUsername), '@');
        if ($clean === '') {
            return null;
        }
        $rows = [];
        if ($isAvailable && $screenId !== null) {
            $rows[] = [
                [
                    'text' => '🛒 اطلب هذه الشاشة الآن',
                    'url' => "https://t.me/{$clean}?start=order_{$screenId}",
                ],
            ];
        }
        $rows[] = [
            [
                'text' => '🔍 ابحث عن شاشة أخرى',
                'url' => "https://t.me/{$clean}?start=from_channel",
            ],
        ];
        return ['inline_keyboard' => $rows];
    }

    public static function buildOrderResultsKeyboard(array $items): ?array
    {
        $rows = [];
        $seenIds = [];
        foreach (array_slice($items, 0, MAX_BOT_RESULTS) as $item) {
            $sid = isset($item['id']) ? (int)$item['id'] : 0;
            if (empty($item['is_available']) || $sid <= 0 || isset($seenIds[$sid])) {
                continue;
            }
            $seenIds[$sid] = true;
            $quality = (string)($item['quality'] ?? '');
            $qualityPart = should_show_quality($quality) ? " ({$quality})" : '';
            $displayName = screen_display_name($item);
            $label = "🛒 طلب {$displayName}{$qualityPart}";
            if (mb_strlen($label, 'UTF-8') > 58) {
                $label = mb_substr($label, 0, 55, 'UTF-8') . '...';
            }
            $rows[] = [
                [
                    'text' => $label,
                    'callback_data' => 'order:' . $sid,
                ],
            ];
        }
        return !empty($rows) ? ['inline_keyboard' => $rows] : null;
    }

    private static function validateChannelSettings(array $settings): void
    {
        if (empty($settings['bot_token'])) {
            throw new InvalidArgumentException('يرجى إدخال توكن البوت (Bot Token) في الإعدادات.');
        }
        if (empty($settings['channel_id'])) {
            throw new InvalidArgumentException(
                'يرجى إدخال معرف القناة (مثل @my_channel أو -100...) في الإعدادات.'
            );
        }
    }

    public function getMe(): array
    {
        $settings = $this->db->loadSettings();
        if (empty($settings['bot_token'])) {
            throw new InvalidArgumentException('يرجى إدخال توكن البوت (Bot Token) في الإعدادات.');
        }
        $res = $this->apiRequest($settings['bot_token'], 'getMe');
        return $res['result'] ?? [];
    }

    public function publishCatalog(bool $onlyAvailable = true): int
    {
        $settings = $this->db->loadSettings();
        self::validateChannelSettings($settings);
        $items = $this->db->listScreens('', $onlyAvailable);
        $posts = format_channel_catalog_posts($items, $settings, $onlyAvailable);
        return $this->sendChannelPosts($settings, $posts);
    }

    public function publishScreen(array $item): int
    {
        $settings = $this->db->loadSettings();
        self::validateChannelSettings($settings);
        $post = format_single_screen_announcement($item, $settings);
        $screenId = isset($item['id']) ? (int)$item['id'] : null;
        $isAvailable = !empty($item['is_available']);
        return $this->sendChannelPosts(
            $settings,
            [$post],
            static fn(string $username): ?array => self::buildSingleScreenChannelKeyboard(
                $username,
                $screenId,
                $isAvailable
            )
        );
    }

    private function sendChannelPosts(
        array $settings,
        array $posts,
        ?callable $keyboardBuilder = null
    ): int {
        $token = (string)$settings['bot_token'];
        $channelId = (string)$settings['channel_id'];
        $builder = $keyboardBuilder ?? [self::class, 'buildChannelKeyboard'];

        try {
            $me = $this->apiRequest($token, 'getMe');
            $username = (string)($me['result']['username'] ?? '');
            $keyboard = $builder($username);
            $sentCount = 0;
            $total = count($posts);
            foreach ($posts as $idx => $text) {
                $isLast = ($idx === $total - 1);
                $payload = [
                    'chat_id' => $channelId,
                    'text' => $text,
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                ];
                if ($isLast && $keyboard !== null) {
                    $payload['reply_markup'] = $keyboard;
                }
                $this->apiRequest($token, 'sendMessage', $payload);
                $sentCount++;
            }
        } catch (TelegramApiException $e) {
            $safeChan = escape_html($channelId);
            throw new RuntimeException("تعذر النشر في القناة ({$safeChan}): {$e->getMessage()}", 0, $e);
        }

        $this->db->addLog("📢 تم نشر {$sentCount} منشور في القناة ({$channelId}).");
        return $sentCount;
    }

    public function broadcastMessage(string $text, bool $includeChannel = false): array
    {
        $cleanText = trim($text);
        if ($cleanText === '') {
            throw new InvalidArgumentException('يرجى كتابة نص الرسالة أولاً.');
        }
        $settings = $this->db->loadSettings();
        $token = (string)$settings['bot_token'];
        if ($token === '') {
            throw new InvalidArgumentException('يرجى إدخال توكن البوت (Bot Token) في الإعدادات.');
        }

        $subscriberIds = $this->db->listSubscriberIds();
        $channelId = (string)$settings['channel_id'];
        if (empty($subscriberIds) && !($includeChannel && $channelId !== '')) {
            throw new InvalidArgumentException(
                'لا يوجد مشتركون مسجلون في البوت بعد (يتم تسجيلهم تلقائياً عند مراسلتهم للبوت).'
            );
        }

        $sent = 0;
        $failed = 0;
        foreach ($subscriberIds as $chatId) {
            try {
                $this->apiRequest($token, 'sendMessage', [
                    'chat_id' => $chatId,
                    'text' => $cleanText,
                    'disable_web_page_preview' => true,
                ]);
                $sent++;
            } catch (TelegramApiException) {
                $failed++;
            }
            usleep(50000);
        }

        if ($includeChannel && $channelId !== '') {
            try {
                $this->apiRequest($token, 'sendMessage', [
                    'chat_id' => $channelId,
                    'text' => $cleanText,
                    'disable_web_page_preview' => true,
                ]);
                $sent++;
            } catch (TelegramApiException $e) {
                $this->db->addLog("⚠️ تعذر الإرسال للقناة: {$e->getMessage()}");
                $failed++;
            }
        }

        $this->db->addLog("📣 رسالة جماعية: تم الإرسال إلى {$sent}، فشل: {$failed}.");
        return ['sent' => $sent, 'failed' => $failed];
    }

    private function broadcastHtmlBatch(
        array $messages,
        bool $includeChannel,
        string $logPrefix
    ): array {
        $settings = $this->db->loadSettings();
        $token = (string)$settings['bot_token'];
        if ($token === '') {
            throw new InvalidArgumentException('يرجى إدخال توكن البوت (Bot Token) في الإعدادات.');
        }

        $subscriberIds = $this->db->listSubscriberIds();
        $channelId = (string)$settings['channel_id'];
        if (empty($subscriberIds) && !($includeChannel && $channelId !== '')) {
            throw new InvalidArgumentException(
                'لا يوجد مشتركون مسجلون في البوت بعد (يتم تسجيلهم تلقائياً عند مراسلتهم للبوت).'
            );
        }

        $sent = 0;
        $failed = 0;
        foreach ($subscriberIds as $chatId) {
            $ok = true;
            foreach ($messages as $msg) {
                try {
                    $payload = [
                        'chat_id' => $chatId,
                        'text' => $msg['html'],
                        'parse_mode' => 'HTML',
                        'disable_web_page_preview' => true,
                    ];
                    if (!empty($msg['subscriber_keyboard'])) {
                        $payload['reply_markup'] = $msg['subscriber_keyboard'];
                    }
                    $this->apiRequest($token, 'sendMessage', $payload);
                } catch (TelegramApiException) {
                    $ok = false;
                    break;
                }
                usleep(50000);
            }
            if ($ok) {
                $sent++;
            } else {
                $failed++;
            }
        }

        if ($includeChannel && $channelId !== '') {
            try {
                $botUsername = null;
                foreach ($messages as $msg) {
                    $chanKb = null;
                    if (!empty($msg['channel_keyboard_builder'])) {
                        if ($botUsername === null) {
                            $me = $this->apiRequest($token, 'getMe');
                            $botUsername = (string)($me['result']['username'] ?? '');
                        }
                        $chanKb = ($msg['channel_keyboard_builder'])($botUsername);
                    }
                    $payload = [
                        'chat_id' => $channelId,
                        'text' => $msg['html'],
                        'parse_mode' => 'HTML',
                        'disable_web_page_preview' => true,
                    ];
                    if ($chanKb !== null) {
                        $payload['reply_markup'] = $chanKb;
                    }
                    $this->apiRequest($token, 'sendMessage', $payload);
                }
                $sent++;
            } catch (TelegramApiException $e) {
                $this->db->addLog("⚠️ تعذر الإرسال للقناة: {$e->getMessage()}");
                $failed++;
            }
        }

        $this->db->addLog("{$logPrefix}: تم الإرسال إلى {$sent}، فشل: {$failed}.");
        return ['sent' => $sent, 'failed' => $failed];
    }

    private function broadcastHtml(
        string $htmlText,
        ?array $subscriberKeyboard,
        ?callable $channelKeyboardBuilder,
        bool $includeChannel,
        string $logPrefix
    ): array {
        return $this->broadcastHtmlBatch(
            [[
                'html' => $htmlText,
                'subscriber_keyboard' => $subscriberKeyboard,
                'channel_keyboard_builder' => $channelKeyboardBuilder,
            ]],
            $includeChannel,
            $logPrefix
        );
    }

    public function broadcastScreen(array $item, bool $includeChannel = false): array
    {
        $settings = $this->db->loadSettings();
        $htmlText = format_single_screen_announcement($item, $settings);
        $subKb = self::buildOrderResultsKeyboard([$item]);
        $screenId = isset($item['id']) ? (int)$item['id'] : null;
        $isAvailable = !empty($item['is_available']);
        $displayName = screen_display_name($item);

        return $this->broadcastHtml(
            $htmlText,
            $subKb,
            static fn(string $username): ?array => self::buildSingleScreenChannelKeyboard(
                $username,
                $screenId,
                $isAvailable
            ),
            $includeChannel,
            "🆕 إرسال شاشة ({$displayName}) للمشتركين"
        );
    }

    public function broadcastNewScreens(array $items, bool $includeChannel = false): array
    {
        $available = array_slice(
            array_values(array_filter($items, static fn(array $i): bool => !empty($i['is_available']))),
            0,
            MAX_BOT_RESULTS
        );
        if (empty($available)) {
            throw new InvalidArgumentException('لا توجد شاشات متوفرة للإرسال.');
        }
        $settings = $this->db->loadSettings();
        $htmlText = format_new_arrivals_post($available, $settings);
        $subKb = self::buildOrderResultsKeyboard($available);
        $count = count($available);

        return $this->broadcastHtml(
            $htmlText,
            $subKb,
            [self::class, 'buildChannelKeyboard'],
            $includeChannel,
            "🆕 إرسال {$count} شاشات جديدة للمشتركين"
        );
    }

    public function broadcastInvoiceArrivals(array $invoice, bool $includeChannel = false): array
    {
        $rawItems = $invoice['items'] ?? [];
        if (empty($rawItems)) {
            throw new InvalidArgumentException('لا توجد مدخلات (شاشات) في هذه الفاتورة للإرسال.');
        }

        $resolvedItems = [];
        foreach ($rawItems as $line) {
            $sid = isset($line['screen_id']) && $line['screen_id'] !== null ? (int)$line['screen_id'] : 0;
            $lineName = trim((string)($line['screen_name'] ?? ''));
            $lineQuality = trim((string)($line['quality'] ?? ''));
            $linePrice = (int)($line['unit_price_dzd'] ?? 0);

            $screen = $sid > 0 ? $this->db->getScreen($sid) : null;
            if ($screen !== null) {
                $resolvedItems[] = [
                    'id' => (int)$screen['id'],
                    'brand' => (string)$screen['brand'],
                    'model' => (string)$screen['model'],
                    'display_name' => screen_display_name($screen),
                    'quality' => $lineQuality !== '' ? $lineQuality : (string)$screen['quality'],
                    'price_dzd' => $linePrice > 0 ? $linePrice : (int)$screen['price_dzd'],
                    'is_available' => !empty($screen['is_available']),
                ];
            } elseif ($lineName !== '') {
                $resolvedItems[] = [
                    'id' => null,
                    'brand' => '',
                    'model' => $lineName,
                    'display_name' => $lineName,
                    'quality' => $lineQuality,
                    'price_dzd' => $linePrice,
                    'is_available' => false,
                ];
            }
        }

        $settings = $this->db->loadSettings();
        $chunks = format_new_arrivals_chunks($resolvedItems, $settings);
        if (empty($chunks)) {
            throw new InvalidArgumentException('لا توجد مدخلات صالحة في هذه الفاتورة للإرسال.');
        }

        $messages = array_map(
            static fn(array $chunk): array => [
                'html' => $chunk['text'],
                'subscriber_keyboard' => self::buildOrderResultsKeyboard($chunk['items']),
                'channel_keyboard_builder' => [self::class, 'buildChannelKeyboard'],
            ],
            $chunks
        );

        $invNumber = trim((string)($invoice['invoice_number'] ?? ''));
        $label = $invNumber !== '' ? " ({$invNumber})" : '';
        $count = count($resolvedItems);
        return $this->broadcastHtmlBatch(
            $messages,
            $includeChannel,
            "🆕 إرسال مدخلات الفاتورة{$label} كدخول سلع جديدة ({$count} صنف)"
        );
    }

    // --- Bot Update Processing (used by bot_worker.php) ---

    private function recordSubscriberFromUser(?array $user): void
    {
        if ($user && empty($user['is_bot']) && isset($user['id'])) {
            $this->db->upsertSubscriber(
                (int)$user['id'],
                (string)($user['username'] ?? ''),
                (string)($user['first_name'] ?? '')
            );
        }
    }

    public function handleUpdate(array $update): void
    {
        $settings = $this->db->loadSettings();
        $token = (string)$settings['bot_token'];
        if ($token === '') {
            return;
        }

        if (isset($update['inline_query'])) {
            $this->handleInlineQuery($token, $update['inline_query'], $settings);
            return;
        }

        if (isset($update['callback_query'])) {
            $this->handleCallbackQuery($token, $update['callback_query'], $settings);
            return;
        }

        if (isset($update['message'])) {
            $this->handleMessage($token, $update['message'], $settings);
        }
    }

    private function handleInlineQuery(string $token, array $inlineQ, array $settings): void
    {
        $searchText = trim((string)($inlineQ['query'] ?? ''));
        $items = array_slice($this->db->listScreens($searchText, true), 0, 15);
        $currency = (string)$settings['currency'];

        $articles = [];
        foreach ($items as $item) {
            $priceStr = format_price((int)$item['price_dzd'], $currency);
            $status = !empty($item['is_available']) ? '✅ متوفرة' : '❌ غير متوفرة';
            $title = screen_display_name($item) . ' (' . (string)$item['quality'] . ')';
            $desc = "{$priceStr} — {$status}";
            $msgHtml = format_single_screen_announcement($item, $settings);
            $articles[] = [
                'type' => 'article',
                'id' => (string)($item['id'] ?? md5($title)),
                'title' => $title,
                'description' => $desc,
                'input_message_content' => [
                    'message_text' => $msgHtml,
                    'parse_mode' => 'HTML',
                ],
            ];
        }

        $this->apiRequest($token, 'answerInlineQuery', [
            'inline_query_id' => $inlineQ['id'],
            'results' => $articles,
            'cache_time' => 5,
        ]);
    }

    private function handleCallbackQuery(string $token, array $cbQuery, array $settings): void
    {
        $user = $cbQuery['from'] ?? null;
        $this->recordSubscriberFromUser($user);

        $this->apiRequest($token, 'answerCallbackQuery', [
            'callback_query_id' => $cbQuery['id'],
        ]);

        $data = (string)($cbQuery['data'] ?? '');
        $message = $cbQuery['message'] ?? null;
        $chatId = $message['chat']['id'] ?? ($user['id'] ?? null);
        if ($chatId === null) {
            return;
        }

        if (str_starts_with($data, 'brand:')) {
            $brand = substr($data, 6);
            $results = $this->db->listScreens('', true, $brand);
            $replyHtml = format_bot_search_reply($brand, $results, $settings);
            $orderKb = self::buildOrderResultsKeyboard($results);
            $payload = [
                'chat_id' => $chatId,
                'text' => $replyHtml,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ];
            if ($orderKb !== null) {
                $payload['reply_markup'] = $orderKb;
            }
            $this->apiRequest($token, 'sendMessage', $payload);
            $this->db->addLog("📱 استعراض ماركة: {$brand} (" . count($results) . ' شاشة)');
            return;
        }

        if (str_starts_with($data, 'order:')) {
            $rawId = substr($data, 6);
            if (ctype_digit($rawId)) {
                $this->beginOrderFlow($token, (int)$chatId, (int)$rawId, $settings);
            }
        }
    }

    private function handleMessage(string $token, array $message, array $settings): void
    {
        $user = $message['from'] ?? null;
        $this->recordSubscriberFromUser($user);

        $chatId = (int)($message['chat']['id'] ?? ($user['id'] ?? 0));
        if ($chatId === 0) {
            return;
        }

        if (isset($message['contact']) && is_array($message['contact'])) {
            $pending = $this->db->getBotState($chatId);
            if (!is_array($pending) || ($pending['step'] ?? '') !== 'phone') {
                return;
            }
            $phone = trim((string)($message['contact']['phone_number'] ?? ''));
            $this->advanceToAddressStep($token, $chatId, $pending, $phone);
            return;
        }

        $text = trim((string)($message['text'] ?? ''));
        if ($text === '') {
            return;
        }

        if (str_starts_with($text, '/start') || str_starts_with($text, '/help')) {
            $this->db->clearBotState($chatId);
            $parts = preg_split('/\s+/', $text, 2);
            $arg = $parts[1] ?? '';
            if (str_starts_with($arg, 'order_')) {
                $rawId = substr($arg, 6);
                if (ctype_digit($rawId)) {
                    $this->beginOrderFlow($token, $chatId, (int)$rawId, $settings);
                    return;
                }
            }

            $brands = $this->db->getBrands(true);
            $kb = self::buildBrandsKeyboard($brands);
            $payload = [
                'chat_id' => $chatId,
                'text' => (string)$settings['welcome_message'],
            ];
            if ($kb !== null) {
                $payload['reply_markup'] = $kb;
            }
            $this->apiRequest($token, 'sendMessage', $payload);
            $who = ($user && !empty($user['username'])) ? '@' . $user['username'] : (string)($user['id'] ?? 'زائر');
            $this->db->addLog("👋 زبون جديد بدأ المحادثة: {$who}");
            return;
        }

        if (str_starts_with($text, '/cancel') || $text === CANCEL_ORDER_TEXT) {
            $this->db->clearBotState($chatId);
            $this->apiRequest($token, 'sendMessage', [
                'chat_id' => $chatId,
                'text' => '❌ تم إلغاء الطلب. يمكنك كتابة اسم أي شاشة للبحث من جديد.',
                'reply_markup' => ['remove_keyboard' => true],
            ]);
            return;
        }

        $pending = $this->db->getBotState($chatId);
        if (is_array($pending)) {
            $step = (string)($pending['step'] ?? '');
            if ($step === 'phone') {
                $digits = preg_replace('/\D+/', '', $text) ?? '';
                if (strlen($digits) < 6) {
                    $this->apiRequest($token, 'sendMessage', [
                        'chat_id' => $chatId,
                        'text' => '⚠️ يرجى إدخال رقم هاتف صحيح (6 أرقام على الأقل) أو الضغط على «📱 إرسال رقم هاتفي»:',
                    ]);
                    return;
                }
                $this->advanceToAddressStep($token, $chatId, $pending, $text);
                return;
            }
            if ($step === 'address') {
                $address = ($text === SKIP_ADDRESS_TEXT) ? '' : $text;
                $this->finalizeOrder($token, $chatId, $user, $pending, $address, $settings);
                return;
            }
        }

        // Standard search query
        $results = $this->db->listScreens($text, true);
        $replyHtml = format_bot_search_reply($text, $results, $settings);
        $orderKb = self::buildOrderResultsKeyboard($results);
        $payload = [
            'chat_id' => $chatId,
            'text' => $replyHtml,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];
        if ($orderKb !== null) {
            $payload['reply_markup'] = $orderKb;
        }
        $this->apiRequest($token, 'sendMessage', $payload);

        $who = ($user && !empty($user['username'])) ? '@' . $user['username'] : (string)($user['id'] ?? 'زبون');
        $this->db->addLog("🔎 بحث من {$who}: «{$text}» ← " . count($results) . ' نتيجة');
    }

    private function beginOrderFlow(string $token, int $chatId, int $screenId, array $settings): void
    {
        $item = $this->db->getScreen($screenId);
        if (!$item || empty($item['is_available'])) {
            $brands = $this->db->getBrands(true);
            $kb = self::buildBrandsKeyboard($brands);
            $payload = [
                'chat_id' => $chatId,
                'text' => "❌ عذراً، هذه الشاشة غير متوفرة حالياً في المخزون.\nيمكنك البحث عن موديل آخر أو اختيار الماركة من القائمة:",
            ];
            if ($kb !== null) {
                $payload['reply_markup'] = $kb;
            }
            $this->apiRequest($token, 'sendMessage', $payload);
            return;
        }

        $this->db->setBotState($chatId, [
            'screen_id' => (int)$item['id'],
            'step' => 'phone',
            'phone' => '',
        ]);

        $priceStr = escape_html(format_price((int)$item['price_dzd'], (string)$settings['currency']));
        $quality = (string)$item['quality'];
        $qualityLine = should_show_quality($quality)
            ? '💎 الجودة: <b>' . escape_html($quality) . "</b>\n"
            : '';

        $promptHtml =
            "🛒 <b>طلب شاشة جديدة</b>\n\n" .
            '📱 الشاشة: <b>' . escape_html((string)$item['display_name']) . "</b>\n" .
            $qualityLine .
            "💰 السعر: <b>{$priceStr}</b>\n\n" .
            '📞 من فضلك أرسل <b>رقم هاتفك</b> الآن (أو اضغط على زر «إرسال رقم هاتفي» بالأسفل):';

        $this->apiRequest($token, 'sendMessage', [
            'chat_id' => $chatId,
            'text' => $promptHtml,
            'parse_mode' => 'HTML',
            'reply_markup' => [
                'keyboard' => [
                    [['text' => '📱 إرسال رقم هاتفي', 'request_contact' => true]],
                    [['text' => CANCEL_ORDER_TEXT]],
                ],
                'resize_keyboard' => true,
                'one_time_keyboard' => true,
            ],
        ]);
    }

    private function advanceToAddressStep(string $token, int $chatId, array $pending, string $phone): void
    {
        $pending['phone'] = $phone;
        $pending['step'] = 'address';
        $this->db->setBotState($chatId, $pending);

        $this->apiRequest($token, 'sendMessage', [
            'chat_id' => $chatId,
            'text' => '📍 أرسل الآن <b>الولاية / العنوان</b> للتوصيل أو الاستلام (أو اضغط «تخطي العنوان»):',
            'parse_mode' => 'HTML',
            'reply_markup' => [
                'keyboard' => [
                    [['text' => SKIP_ADDRESS_TEXT]],
                    [['text' => CANCEL_ORDER_TEXT]],
                ],
                'resize_keyboard' => true,
                'one_time_keyboard' => true,
            ],
        ]);
    }

    private function finalizeOrder(
        string $token,
        int $chatId,
        ?array $user,
        array $pending,
        string $address,
        array $settings
    ): void {
        $this->db->clearBotState($chatId);

        $screenId = isset($pending['screen_id']) ? (int)$pending['screen_id'] : null;
        $item = $screenId !== null ? $this->db->getScreen($screenId) : null;
        if (!$item || empty($item['is_available'])) {
            $this->apiRequest($token, 'sendMessage', [
                'chat_id' => $chatId,
                'text' => '❌ عذراً، نفدت كمية هذه الشاشة قبل إتمام الطلب.',
                'reply_markup' => ['remove_keyboard' => true],
            ]);
            return;
        }

        $username = (string)($user['username'] ?? '');
        $fullName = $user
            ? trim(((string)($user['first_name'] ?? '')) . ' ' . ((string)($user['last_name'] ?? '')))
            : '';
        $phone = trim((string)($pending['phone'] ?? ''));

        $order = $this->db->createOrder(
            (int)$item['id'],
            (string)$item['display_name'],
            (string)$item['quality'],
            (int)$item['price_dzd'],
            $user ? (int)$user['id'] : $chatId,
            $phone,
            $username,
            $fullName,
            $address
        );

        $priceStr = escape_html(format_price((int)$order['price_dzd'], (string)$settings['currency']));
        $confirmLines = [
            "✅ <b>تم استلام طلبك بنجاح! (رقم الطلب: #{$order['id']})</b>",
            '',
            '📱 الشاشة: <b>' . escape_html((string)$order['screen_name']) . '</b>',
        ];
        if (should_show_quality((string)$order['quality'])) {
            $confirmLines[] = '💎 الجودة: <b>' . escape_html((string)$order['quality']) . '</b>';
        }
        $confirmLines[] = "💰 السعر: <b>{$priceStr}</b>";
        $confirmLines[] = '📞 الهاتف: <b>' . escape_html((string)$order['customer_phone']) . '</b>';
        if ($order['customer_address'] !== '') {
            $confirmLines[] = '📍 العنوان: <b>' . escape_html((string)$order['customer_address']) . '</b>';
        }
        $confirmLines[] = '';
        $confirmLines[] = '⏳ سنتواصل معك قريباً لتأكيد الطلب.';

        $this->apiRequest($token, 'sendMessage', [
            'chat_id' => $chatId,
            'text' => implode("\n", $confirmLines),
            'parse_mode' => 'HTML',
            'reply_markup' => ['remove_keyboard' => true],
        ]);

        $who = $username !== '' ? "@{$username}" : ($fullName !== '' ? $fullName : (string)$chatId);
        $this->db->addLog("🛒 طلب جديد #{$order['id']} من {$who}: {$order['screen_name']} ({$order['customer_phone']})");

        if (!empty($settings['admin_chat_id'])) {
            $this->notifyAdminOfOrder($token, $settings, $order);
        }
    }

    private function notifyAdminOfOrder(string $token, array $settings, array $order): void
    {
        $priceStr = escape_html(format_price((int)$order['price_dzd'], (string)$settings['currency']));
        $customerLabel = $order['customer_username'] !== ''
            ? '@' . escape_html((string)$order['customer_username'])
            : escape_html((string)($order['customer_name'] ?: $order['customer_chat_id']));

        $lines = [
            "🔔 <b>طلب شاشة جديد #{$order['id']}</b>",
            '',
            '📱 الشاشة: <b>' . escape_html((string)$order['screen_name']) . '</b>',
        ];
        if (should_show_quality((string)$order['quality'])) {
            $lines[] = '💎 الجودة: <b>' . escape_html((string)$order['quality']) . '</b>';
        }
        $lines[] = "💰 السعر: <b>{$priceStr}</b>";
        $lines[] = "👤 الزبون: {$customerLabel}";
        $lines[] = '📞 الهاتف: <b>' . escape_html((string)$order['customer_phone']) . '</b>';
        if ($order['customer_address'] !== '') {
            $lines[] = '📍 العنوان: ' . escape_html((string)$order['customer_address']);
        }

        try {
            $this->apiRequest($token, 'sendMessage', [
                'chat_id' => $settings['admin_chat_id'],
                'text' => implode("\n", $lines),
                'parse_mode' => 'HTML',
            ]);
        } catch (TelegramApiException $e) {
            $this->db->addLog("⚠️ تعذر إرسال إشعار الطلب للمدير: {$e->getMessage()}");
        }
    }
}
