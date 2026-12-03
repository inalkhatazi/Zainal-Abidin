<?php

declare(strict_types=1);

$sourceDir = rtrim(getenv('SOURCE_DIR') ?: '/var/www/khatazi.com', '/');
$outputDir = rtrim(getenv('OUTPUT_DIR') ?: dirname(__DIR__), '/');
$buildUrl = 'https://static.local';

foreach ([
    'APP_ENV' => 'production',
    'APP_DEBUG' => 'false',
    'APP_URL' => $buildUrl,
    'LOG_CHANNEL' => 'stderr',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => $sourceDir.'/database/database.sqlite',
] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

if (! is_dir($sourceDir)) {
    fwrite(STDERR, "Source directory not found: {$sourceDir}\n");
    exit(1);
}

if (! is_file($sourceDir.'/public/build/manifest.json')) {
    fwrite(STDERR, "Compiled Vite assets not found. Run \"npm run build\" in {$sourceDir} first.\n");
    exit(1);
}

chdir($sourceDir);

require $sourceDir.'/vendor/autoload.php';

$app = require $sourceDir.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

config(['app.url' => $buildUrl]);
Illuminate\Support\Facades\URL::forceRootUrl($buildUrl);
view()->share('errors', new Illuminate\Support\ViewErrorBag);

$defaults = config('portfolio.defaults', []);
$storedContent = Illuminate\Support\Facades\Schema::hasTable('portfolio_contents')
    ? App\Models\PortfolioContent::query()->pluck('data', 'section')->all()
    : [];

$content = array_replace($defaults, $storedContent);

foreach ($defaults as $section => $defaultValue) {
    if (! isset($content[$section]) || ! is_array($content[$section])) {
        $content[$section] = $defaultValue;

        continue;
    }

    foreach ($defaultValue as $locale => $localeDefaults) {
        if (! isset($content[$section][$locale]) || ! is_array($content[$section][$locale])) {
            $content[$section][$locale] = $localeDefaults;

            continue;
        }

        $content[$section][$locale] = array_merge($localeDefaults, $content[$section][$locale]);
    }
}

$reviews = Illuminate\Support\Facades\Schema::hasTable('reviews')
    ? App\Models\Review::query()->approved()->latest()->orderByDesc('id')->get()
    : collect();

function copyTree(string $source, string $destination): void
{
    if (! is_dir($source)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($iterator as $item) {
        $target = $destination.'/'.substr($item->getPathname(), strlen($source) + 1);

        if ($item->isDir()) {
            if (! is_dir($target)) {
                mkdir($target, 0775, true);
            }

            continue;
        }

        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }

        copy($item->getPathname(), $target);
    }
}

function removeTree(string $path): void
{
    if (! file_exists($path)) {
        return;
    }

    if (is_file($path) || is_link($path)) {
        unlink($path);

        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($path);
}

function renderPage(string $locale, array $content, $reviews, string $buildUrl): string
{
    $html = view('portfolio', [
        'locale' => $locale,
        'content' => $content,
        'reviews' => $reviews,
    ])->render();

    $isEn = $locale === 'en';
    $email = 'zainal_abidin@khatazi.com';

    foreach ($content['contact'][$locale]['items'] as $item) {
        if (($item['channel'] ?? null) === 'email') {
            $email = $item['value'];
            break;
        }
    }

    $subject = rawurlencode($isEn ? 'Collaboration review' : 'Ulasan kolaborasi');
    $note = $isEn
        ? 'This site is static, so reviews are sent by email. Reviews are published after moderation.'
        : 'Situs ini statis, sehingga ulasan dikirim melalui email. Ulasan tampil setelah ditinjau.';
    $label = $content['reviews'][$locale]['submit_label'];

    $replacement = '<div class="reviews-form">'
        .'<p>'.e($note).'</p>'
        .'<a class="btn btn-primary reviews-submit" href="mailto:'.e($email).'?subject='.$subject.'">'
        .e($label)
        .'</a>'
        .'</div>';

    $html = preg_replace(
        '#<form method="POST" action="[^"]*" class="reviews-form">.*?</form>#s',
        $replacement,
        $html,
        1,
    ) ?? $html;

    $html = str_replace($buildUrl, '', $html);
    $html = str_replace('href=""', 'href="/"', $html);
    $html = str_replace('href="/en"', 'href="/en/"', $html);

    return $html;
}

removeTree($outputDir.'/en');
removeTree($outputDir.'/build');
removeTree($outputDir.'/vendor');
removeTree($outputDir.'/images');

foreach (['index.html', 'favicon.ico', 'robots.txt'] as $file) {
    removeTree($outputDir.'/'.$file);
}

if (! is_dir($outputDir.'/en')) {
    mkdir($outputDir.'/en', 0775, true);
}

file_put_contents($outputDir.'/index.html', renderPage('id', $content, $reviews, $buildUrl));
file_put_contents($outputDir.'/en/index.html', renderPage('en', $content, $reviews, $buildUrl));

copyTree($sourceDir.'/public/build', $outputDir.'/build');
copyTree($sourceDir.'/public/vendor', $outputDir.'/vendor');
copyTree($sourceDir.'/public/images', $outputDir.'/images');

foreach (['favicon.ico', 'robots.txt'] as $file) {
    if (is_file($sourceDir.'/public/'.$file)) {
        copy($sourceDir.'/public/'.$file, $outputDir.'/'.$file);
    }
}

fwrite(STDOUT, "Static site generated in {$outputDir}\n");
