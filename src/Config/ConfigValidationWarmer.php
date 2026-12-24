<?php

declare(strict_types=1);

namespace Tomvondracek\Altcha\Config;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;
use Symfony\Component\Routing\RouterInterface;
use Tomvondracek\Altcha\Challenge\HmacKeyProvider;
use Tomvondracek\Altcha\Exception\InvalidConfigurationException;

/**
 * Validates the configuration while `cache:clear` or `cache:warmup` warms the cache, and the
 * signing key and the names under `routes` as soon as the config protects something, so a mistake
 * fails the deploy instead of quietly switching the protection off at runtime (Protection).
 * Form names can't be checked: forms are made while a request runs.
 *
 * Optional: those commands run optional warmers, but a web request that rebuilds the container
 * (after Bolt's "Clear the cache", which runs `cache:clear --no-warmup`, or a changed config file)
 * doesn't. As a required warmer, it would turn that visitor's request into an error page, while
 * every later request runs with the protection off anyway.
 *
 * The key is not checked while nothing is protected: right after `composer require`, on a site
 * that still has the placeholder APP_SECRET, Composer's `cache:clear` must not fail.
 */
final readonly class ConfigValidationWarmer implements CacheWarmerInterface
{
    public function __construct(
        private AltchaConfigLoader $configLoader,
        private HmacKeyProvider $keys,
        private RouterInterface $router,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function isOptional(): bool
    {
        return true;
    }

    /**
     * @return list<string>
     */
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        $this->configLoader->reset();
        $config = $this->configLoader->load();
        if ($config->enabled && ($config->loginProfile !== null || $config->forms !== [] || $config->routes !== [])) {
            $this->keys->signatureKey();
            $this->assertRoutesExist($config);
        }

        foreach ($config->enabled ? $config->profiles : [] as $profile) {
            if ($profile->challenge->isTooHard()) {
                $this->logger->warning('ALTCHA: challenges of the profile "{profile}" can take longer than the 90 seconds after which the widget gives up. Lower `cost` × `counter_max` to {max} at most.', [
                    'profile' => $profile->name,
                    'max' => ChallengeSettings::MAX_WORK,
                ]);
            }
        }

        return [];
    }

    /**
     * By the name in the request's `_route`, which is what the guard compares.
     */
    private function assertRoutesExist(AltchaConfig $config): void
    {
        if ($config->routes === []) {
            return;
        }

        $known = [];
        foreach ($this->router->getRouteCollection() as $name => $route) {
            // `contact.cs` is `contact` in a request.
            $canonical = $route->getDefault('_canonical_route');
            $known[is_string($canonical) ? $canonical : $name] = true;
        }

        foreach (array_keys($config->routes) as $name) {
            if (! isset($known[$name])) {
                throw InvalidConfigurationException::at('routes.' . $name, 'there is no such route, so nothing would be protected.');
            }
        }
    }
}
