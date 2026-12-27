<?php
declare(strict_types=1);

function hudson_config(string $file): array
{
    static $cache = [];

    if (!isset($cache[$file])) {
        $path = HUDSON_ROOT . '/config/' . $file . '.php';
        $cache[$file] = is_file($path) ? require $path : [];
    }

    return $cache[$file];
}

function hudson_url(string $path = ''): string
{
    return '/' . ltrim($path, '/');
}

function hudson_asset(string $path): string
{
    $path=ltrim($path,'/');$file=HUDSON_ROOT.'/assets/'.$path;$version=is_file($file)?(string)(filemtime($file)?:''):'';return hudson_url('assets/'.$path).($version!==''?'?v='.rawurlencode($version):'');
}

function hudson_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function hudson_phone_normalize(string $phone, string $countryCode = 'US'): string
{
    $phone = trim($phone);
    if ($phone === '') return '';
    $phone = preg_replace('/\s*(?:ext\.?|extension|x)\s*\d+\s*$/i', '', $phone) ?? $phone;
    $international = str_starts_with($phone, '+') || str_starts_with($phone, '00');
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if ($digits === '') return '';
    if (str_starts_with($phone, '00')) $digits = substr($digits, 2);

    $countryCode = strtoupper(trim($countryCode ?: 'US'));
    if (in_array($countryCode, ['US', 'CA'], true)) {
        if (strlen($digits) === 10) $digits = '1' . $digits;
        if (strlen($digits) === 11 && $digits[0] === '1') return '+' . $digits;
    }
    if ($international && strlen($digits) >= 8 && strlen($digits) <= 15) return '+' . $digits;

    $callingCodes = [
        'GB'=>'44','AU'=>'61','NZ'=>'64','MX'=>'52','IN'=>'91','DE'=>'49','FR'=>'33','ES'=>'34','IT'=>'39',
        'NL'=>'31','IE'=>'353','JP'=>'81','CN'=>'86','PH'=>'63','BR'=>'55','ZA'=>'27','SG'=>'65','AE'=>'971',
    ];
    $callingCode = $callingCodes[$countryCode] ?? '';
    if ($callingCode !== '') {
        if (str_starts_with($digits, $callingCode) && strlen($digits) >= 8 && strlen($digits) <= 15) return '+' . $digits;
        $national = ltrim($digits, '0');
        if ($national !== '' && strlen($callingCode . $national) <= 15) return '+' . $callingCode . $national;
    }
    return strlen($digits) >= 8 && strlen($digits) <= 15 ? '+' . $digits : '';
}

function hudson_phone_for_storage(string $phone, string $countryCode = 'US'): ?string
{
    $phone = trim($phone);
    if ($phone === '') return null;
    $normalized = hudson_phone_normalize($phone, $countryCode);
    return $normalized !== '' ? $normalized : substr($phone, 0, 50);
}

function hudson_cart_count(): int
{
    if(function_exists('hudson_cart_items'))return count(hudson_cart_items());
    if(session_status()===PHP_SESSION_ACTIVE&&isset($_SESSION['hudson_checkout_cart']['items'])&&is_array($_SESSION['hudson_checkout_cart']['items']))return count($_SESSION['hudson_checkout_cart']['items']);
    if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['cart']) && is_array($_SESSION['cart'])) {
        return array_sum(array_map(
            static fn ($item): int => max(0, (int) ($item['quantity'] ?? 1)),
            $_SESSION['cart']
        ));
    }

    return 0;
}

function hudson_page_start(array $page): void
{
    hudson_report_visit();
    $defaults = [
        'title' => hudson_company(),
        'description' => hudson_setting('site_intro'),
        'canonical' => hudson_site_url(),
        'page' => '',
        'robots' => 'index, follow, max-image-preview:large',
        'type' => 'website',
        'image' => '',
        'bodyClass' => '',
        'header' => true,
        'styles' => [],
    ];
    $page = array_merge($defaults, $page);

    require HUDSON_ROOT . '/app/Views/partials/head.php';
    if ($page['header']) require HUDSON_ROOT . '/app/Views/partials/header.php';
}

function hudson_page_end(array $options = []): void
{
    $options = array_merge(['footer' => true], $options);

    if ($options['footer']) {
        require HUDSON_ROOT . '/app/Views/partials/footer.php';
    }

    require HUDSON_ROOT . '/app/Views/partials/scripts.php';
}
