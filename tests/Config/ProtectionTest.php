<?php

declare(strict_types=1);

namespace Tomvondracek\Altcha\Tests\Config;

use Bolt\Configuration\Config;
use Closure;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Tomvondracek\Altcha\Challenge\HmacKeyProvider;
use Tomvondracek\Altcha\Config\AltchaConfigLoader;
use Tomvondracek\Altcha\Config\ConfigValidationWarmer;
use Tomvondracek\Altcha\Config\Protection;
use Tomvondracek\Altcha\Exception\InvalidConfigurationException;
use Tomvondracek\Altcha\Log\LogThrottle;
use Tomvondracek\Altcha\Tests\AltchaTestTrait;

/**
 * An invalid config or a weak key switches off the automatic protection instead of breaking every
 * form and the login, and fails the cache warm-up instead.
 */
final class ProtectionTest extends TestCase
{
    use AltchaTestTrait;

    private const STRONG = '0123456789abcdef0123456789abcdef';

    public function testActiveWithAValidConfigAndAStrongKey(): void
    {
        $protection = new Protection($this->configLoader(), new HmacKeyProvider(self::STRONG), new NullLogger(), $this->assets());

        self::assertNotNull($protection->activeConfig());
    }

    public function testOffWhenDisabled(): void
    {
        $protection = new Protection($this->configLoader([
            'enabled' => false,
        ]), new HmacKeyProvider(self::STRONG), new NullLogger(), $this->assets());

        self::assertNull($protection->activeConfig());
    }

    public function testInvalidConfigSwitchesItOffAndIsLoggedOnce(): void
    {
        $logger = $this->logger();
        $loader = $this->brokenLoader("challenge:\n  cost: lots\n", $logger);
        $protection = new Protection($loader, new HmacKeyProvider(self::STRONG), $logger, $this->assets());

        self::assertNull($protection->activeConfig());
        self::assertNull($protection->activeConfig());
        self::assertCount(1, $logger->records);
        self::assertSame('critical', $logger->records[0][0]);
        self::assertStringContainsString('challenge.cost', $logger->records[0][1]);
    }

    public function testInvalidYamlIsAConfigurationError(): void
    {
        $loader = $this->brokenLoader("challenge: [unclosed\n");

        self::assertNull($loader->tryLoad());

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('not valid YAML');

        $loader->load();
    }

    public function testWeakKeySwitchesItOffAndIsLoggedOnce(): void
    {
        $logger = $this->logger();
        $protection = new Protection($this->configLoader(), new HmacKeyProvider('!ChangeMe!'), $logger, $this->assets());

        self::assertNull($protection->activeConfig());
        self::assertNull($protection->activeConfig());
        self::assertCount(1, $logger->records);
        self::assertStringContainsString('ALTCHA_HMAC_KEY', $logger->records[0][1]);

        $protection->reset();
        $protection->activeConfig();
        self::assertCount(2, $logger->records, 'logged again in the next request of a worker');
    }

    /**
     * Without the published widget no visitor could solve a challenge: every automatic check stands
     * down (the password reset forms too, not only the login).
     */
    public function testUnpublishedWidgetSwitchesItOffAndIsLoggedOnce(): void
    {
        $logger = $this->logger();
        $protection = new Protection($this->configLoader(), new HmacKeyProvider(self::STRONG), $logger, $this->assets(false));

        self::assertNull($protection->activeConfig());
        self::assertNull($protection->activeConfig());
        self::assertCount(1, $logger->records);
        self::assertSame('critical', $logger->records[0][0]);
        self::assertStringContainsString('extensions:configure', $logger->records[0][1]);

        self::assertNotNull((new Protection($this->configLoader(), new HmacKeyProvider(self::STRONG), $logger, $this->assets()))->activeConfig());
    }

    /**
     * Logged once per request, and with a LogThrottle once per window across requests: a broken
     * setup must not turn into a critical alert per request.
     */
    public function testProblemsAreLoggedOncePerWindowAcrossRequests(): void
    {
        $logger = $this->logger();
        $throttle = new LogThrottle(new ArrayAdapter());
        $broken = $this->tempDir();
        file_put_contents($broken . '/tomvondracek-altcha.yaml', "enabled: maybe\n");

        // One new instance per request, as in PHP-FPM.
        for ($i = 0; $i < 5; ++$i) {
            (new Protection($this->configLoader(), new HmacKeyProvider('!ChangeMe!'), $logger, $this->assets(), $throttle))->activeConfig();
            (new AltchaConfigLoader($this->boltConfig($broken), $logger, $throttle))->tryLoad();
        }

        self::assertCount(2, $logger->records, 'the weak key and the invalid config, once each');
    }

    public function testLoaderResetReadsTheFileAgain(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/tomvondracek-altcha.yaml', "field_name: first\n");
        $loader = new AltchaConfigLoader($this->boltConfig($dir));
        self::assertSame('first', $loader->load()->fieldName);

        file_put_contents($dir . '/tomvondracek-altcha.yaml', "field_name: second\n");
        $loader->reset();

        self::assertSame('second', $loader->load()->fieldName);
    }

    public function testWarmerFailsTheDeployOnAnInvalidConfig(): void
    {
        $warmer = new ConfigValidationWarmer($this->brokenLoader("enabled: maybe\n"), new HmacKeyProvider(self::STRONG), self::createStub(RouterInterface::class));

        // Optional: `cache:clear` and `cache:warmup` run it, a web request that rebuilds the
        // container doesn't (it would fail that visitor's request).
        self::assertTrue($warmer->isOptional());

        $this->expectException(InvalidConfigurationException::class);

        $warmer->warmUp('/tmp');
    }

    /**
     * @param Closure(string): void $write
     */
    #[DataProviderExternal(AltchaConfigLoaderTest::class, 'unusableFiles')]
    public function testWarmerFailsTheDeployOnAFileThatCantBeUsed(Closure $write): void
    {
        $dir = $this->tempDir();
        $write($dir);
        $warmer = new ConfigValidationWarmer(new AltchaConfigLoader($this->boltConfig($dir)), new HmacKeyProvider(self::STRONG), self::createStub(RouterInterface::class));

        $this->expectException(InvalidConfigurationException::class);

        $warmer->warmUp('/tmp');
    }

    public function testWarmerChecksTheKeyOnceSomethingIsProtected(): void
    {
        $warmer = new ConfigValidationWarmer($this->configLoader([
            'bolt' => [
                'login' => true,
            ],
        ]), new HmacKeyProvider('!ChangeMe!'), self::createStub(RouterInterface::class));

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('APP_SECRET');

        $warmer->warmUp('/tmp');
    }

    /**
     * Right after `composer require`, Composer runs cache:clear: a site that still has Bolt's
     * placeholder APP_SECRET must not fail while nothing is protected.
     */
    public function testWarmerIgnoresAWeakKeyWhileNothingIsProtected(): void
    {
        $warmer = new ConfigValidationWarmer($this->configLoader(), new HmacKeyProvider('!ChangeMe!'), self::createStub(RouterInterface::class));

        self::assertSame([], $warmer->warmUp('/tmp'));
    }

    private function brokenLoader(string $yaml, ?AbstractLogger $logger = null): AltchaConfigLoader
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/tomvondracek-altcha.yaml', $yaml);

        return $logger === null
            ? new AltchaConfigLoader($this->boltConfig($dir))
            : new AltchaConfigLoader($this->boltConfig($dir), $logger);
    }

    private function boltConfig(string $dir): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getPath')
            ->willReturn($dir);

        return $config;
    }

    /**
     * @return AbstractLogger&object{records: list<array{string, string}>}
     */
    private function logger(): AbstractLogger
    {
        return new class() extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $text = (string) $message;
                foreach ($context as $key => $value) {
                    if (is_string($value)) {
                        $text = str_replace('{' . $key . '}', $value, $text);
                    }
                }

                $this->records[] = [is_string($level) ? $level : '', $text];
            }
        };
    }

    /**
     * A misspelled name would leave the form unprotected, without a word.
     */
    public function testWarmerFailsTheDeployOnARouteThatDoesNotExist(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('routes.newsletter_subcribe');

        $this->warmer([
            'routes' => [
                'newsletter_subcribe' => true,
            ],
        ])->warmUp('/tmp');
    }

    public function testWarmerKnowsRoutesByTheNameOfTheRequest(): void
    {
        self::assertSame([], $this->warmer([
            'routes' => [
                'newsletter_subscribe' => true,
                // `contact.cs` and `contact.en`: Symfony names the request's route `contact`.
                'contact' => true,
            ],
        ])->warmUp('/tmp'));
    }

    /**
     * The widget gives up after 90 seconds. With the hidden widget, nobody would know why.
     */
    #[TestWith([10_000, 10_000, false])]
    #[TestWith([10_000, 10_001, true])]
    #[TestWith([1_000, 100_000, false])]
    #[TestWith([200, 1_000_000, true])]
    public function testWarmerWarnsAboutChallengesThatTakeTooLong(int $cost, int $counterMax, bool $warns): void
    {
        $logger = new class() extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->messages[] = json_encode($context, JSON_THROW_ON_ERROR);
            }
        };

        $this->warmer([
            'profiles' => [
                'hard' => [
                    'challenge' => [
                        'cost' => $cost,
                        'counter_max' => $counterMax,
                    ],
                ],
            ],
        ], $logger)->warmUp('/tmp');

        self::assertCount($warns ? 1 : 0, $logger->messages);
        self::assertStringContainsString($warns ? 'hard' : '', implode('', $logger->messages));
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private function warmer(array $config, ?AbstractLogger $logger = null): ConfigValidationWarmer
    {
        $routes = new RouteCollection();
        $routes->add('newsletter_subscribe', new Route('/newsletter'));
        foreach (['cs' => '/kontakt', 'en' => '/en/contact'] as $locale => $path) {
            $routes->add('contact.' . $locale, new Route($path, [
                '_locale' => $locale,
                '_canonical_route' => 'contact',
            ]));
        }
        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn($routes);

        return new ConfigValidationWarmer($this->configLoader($config), new HmacKeyProvider(self::STRONG), $router, $logger ?? new NullLogger());
    }
}
