<?php
defined('ABSPATH') || exit;

final class WPRP_Findings {
    public static function from_report(array $report) {
        $findings = array();
        $php = (float) ($report['total_seconds'] ?? 0);
        $wait = (float) ($report['browser']['ttfb_ms'] ?? 0) / 1000;
        $load = (float) ($report['browser']['load_ms'] ?? 0) / 1000;
        $sql = (float) ($report['query_seconds'] ?? 0);

        if ($wait >= 1 && $load >= $wait && $wait >= $load / 2) {
            $findings[] = array(
                'بیشتر زمان بارگذاری پیش از دریافت اولین پاسخ گذشته است',
                sprintf('مرورگر %s ثانیه برای اولین پاسخ منتظر بود و بارگذاری پس از %s ثانیه کامل شد.', number_format_i18n($wait, 1), number_format_i18n($load, 1)),
                'همین صفحه را چند بار در شرایط مشابه آزمایش کنید. برای صفحات عمومی، حالت مهمان را هم جداگانه بررسی کنید.',
            );
        }

        if ($php >= 1) {
            $findings[] = array(
                'پردازش درخواست در وردپرس زمان‌بر بوده است',
                sprintf('پروفایلر %s ثانیه از پردازش درخواست را ثبت کرده است. این اندازه‌گیری به‌تنهایی وضعیت هاست را مشخص نمی‌کند.', number_format_i18n($php, 1)),
                'اگر کندی فقط روی این صفحه رخ می‌دهد، زمان آن را با یک صفحه مشابه مقایسه کنید.',
            );
        }

        if ($sql >= 0.2 && $php > 0 && $sql >= $php / 4) {
            $findings[] = array(
                'دیتابیس بخش قابل توجهی از زمان ثبت‌شده را مصرف کرده است',
                sprintf('مجموع زمان پرس‌وجوهای دیتابیس %s ثانیه بوده است.', number_format_i18n($sql, 2)),
                'بخش کندترین پرس‌وجوها را برای بررسی به پشتیبان سایت بدهید.',
            );
            return $findings;
        }

        $slowest = array();
        foreach (($report['callbacks'] ?? array()) as $callback) {
            if (($callback['self_ms'] ?? 0) > ($slowest['self_ms'] ?? 0)) {
                $slowest = $callback;
            }
        }
        if (($slowest['self_ms'] ?? 0) >= 200) {
            $shipping = ($slowest['hook'] ?? '') === 'woocommerce_shipping_packages';
            $findings[] = array(
                $shipping ? 'پردازش بسته‌های ارسال زمان‌بر بوده است' : 'یکی از عملیات وردپرس زمان‌بر بوده است',
                sprintf('%s میلی‌ثانیه زمان مستقیم برای این عملیات ثبت شده است (%s).', number_format_i18n($slowest['self_ms']), $slowest['component'] ?? 'منبع نامشخص'),
                $shipping ? 'سبد خالی و سبد دارای کالا را مقایسه کنید. اگر اختلاف تکرار شد، زمان روش‌های ارسال را جداگانه بررسی کنید.' : 'همین عملیات را دوباره آزمایش کنید. اگر نتیجه تکرار شد، بخش جزئیات فنی را به پشتیبان سایت بدهید.',
            );
        }

        return $findings;
    }
}
