<?php
/**
 * Domain constants and defaults for Phone Screen Inventory & Telegram Bot.
 */

declare(strict_types=1);

const QUALITY_OPTIONS = [
    'أصلي (Original)',
    'OLED',
    'Incell',
    'TFT / عادي',
    'AMOLED',
    'أصلي مسحوب (Pulled)',
];

const BRAND_SUGGESTIONS = [
    'Samsung',
    'iPhone',
    'Xiaomi',
    'Redmi',
    'Oppo',
    'Realme',
    'Huawei',
    'Vivo',
    'Infinix',
    'Tecno',
    'Honor',
    'OnePlus',
];

const ORDER_STATUS_PENDING = 'pending';
const ORDER_STATUS_CONFIRMED = 'confirmed';
const ORDER_STATUS_DELIVERED = 'delivered';
const ORDER_STATUS_CANCELLED = 'cancelled';

const ORDER_STATUS_LABELS = [
    ORDER_STATUS_PENDING => '⏳ قيد الانتظار',
    ORDER_STATUS_CONFIRMED => '✅ مؤكد',
    ORDER_STATUS_DELIVERED => '📦 تم التسليم',
    ORDER_STATUS_CANCELLED => '❌ ملغى',
];

const INVOICE_TYPE_SALE = 'sale';
const INVOICE_TYPE_PURCHASE = 'purchase';

const INVOICE_TYPE_LABELS = [
    INVOICE_TYPE_SALE => '🧾 فاتورة بيع',
    INVOICE_TYPE_PURCHASE => '📥 فاتورة شراء',
];

const DEFAULT_WELCOME_MESSAGE =
    "مرحباً بك! 👋\n" .
    "أرسل اسم الهاتف أو الموديل (مثال: A52 أو iPhone 13) " .
    "لمعرفة توفر الشاشة والسعر فوراً.";

function default_settings(): array
{
    return [
        'bot_token' => '',
        'channel_id' => '',
        'shop_name' => 'متجر شاشات الهواتف',
        'contact_phone' => '',
        'currency' => 'دج',
        'welcome_message' => DEFAULT_WELCOME_MESSAGE,
        'auto_start_bot' => true,
        'admin_chat_id' => '',
        'low_stock_threshold' => 2,
        'notify_customer' => true,
        'daily_backup' => true,
    ];
}
