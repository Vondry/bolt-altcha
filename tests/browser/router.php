<?php

declare(strict_types=1);

/*
 * Router of PHP's built-in server for tests/browser/widget.test.mjs: the site of the E2E tests,
 * with the widget's real files and the package's default config, in a real browser.
 *
 * SITE_DIR  an empty directory for the project; the test creates and removes it
 * SITE_CSP  Content-Security-Policy of every page
 */

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;
use Tomvondracek\Altcha\Assets\AssetsStatus;
use Tomvondracek\Altcha\Config\AltchaConfigLoader;
use Tomvondracek\Altcha\Tests\E2E\App\E2EKernel;
use Tomvondracek\Altcha\Widget\WidgetRenderer;

$repository = dirname(__DIR__, 2);
require $repository . '/vendor/autoload.php';

$uri = $_SERVER['REQUEST_URI'] ?? null;
$path = is_string($uri) ? (string) parse_url($uri, PHP_URL_PATH) : '/';
$asset = realpath($repository . '/assets/altcha' . mb_substr($path, mb_strlen(WidgetRenderer::ASSETS_PATH)));
if (str_starts_with($path, WidgetRenderer::ASSETS_PATH . '/') && $asset !== false && str_starts_with($asset, $repository . '/assets/altcha/')) {
    header('Content-Type: ' . (str_ends_with($asset, '.css') ? 'text/css' : 'text/javascript'));
    readfile($asset);

    return;
}

$projectDir = (string) getenv('SITE_DIR');
if (! is_dir($projectDir . '/config')) {
    $filesystem = new Filesystem();
    $filesystem->mkdir([$projectDir . '/vendor/tomvondracek', $projectDir . '/var/data']);
    $filesystem->symlink($repository, $projectDir . '/vendor/tomvondracek/bolt-altcha');
    $filesystem->dumpFile(AssetsStatus::directory($projectDir, 'public') . '/' . AssetsStatus::VERSION_FILE, WidgetRenderer::ASSETS_VERSION);
    $filesystem->dumpFile($projectDir . '/config/extensions/' . AltchaConfigLoader::CONFIG_BASENAME . '.yaml', Yaml::dump([
        'bolt' => [
            'login' => true,
            'reset_password' => true,
        ],
        'routes' => [
            'newsletter_subscribe' => true,
        ],
        'on_route_failure' => 'reject',
    ], 4));
}

$kernel = new E2EKernel($projectDir, false);
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->headers->set('Content-Security-Policy', (string) getenv('SITE_CSP'));
$response->send();
$kernel->terminate($request, $response);
