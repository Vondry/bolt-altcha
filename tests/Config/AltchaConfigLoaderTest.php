<?php

declare(strict_types=1);

namespace Tomvondracek\Altcha\Tests\Config;

use Bolt\Configuration\Config;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Tomvondracek\Altcha\Config\AltchaConfigLoader;
use Tomvondracek\Altcha\Exception\InvalidConfigurationException;
use Tomvondracek\Altcha\Tests\AltchaTestTrait;

final class AltchaConfigLoaderTest extends TestCase
{
    use AltchaTestTrait;

    public function testWithoutAProjectFileThePackageDefaultsApply(): void
    {
        $loader = new AltchaConfigLoader($this->boltConfig($this->tempDir()));

        self::assertSame(['default', 'login'], array_keys($loader->load()->profiles));
    }

    public function testLocalFileOverridesSingleKeys(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/tomvondracek-altcha.yaml', <<<'YAML'
            field_name: captcha
            challenge:
              cost: 2000
              expires: 300
            bolt:
              login: true
            YAML);
        file_put_contents($dir . '/tomvondracek-altcha_local.yaml', <<<'YAML'
            enabled: false
            challenge:
              cost: 10
            YAML);

        $config = (new AltchaConfigLoader($this->boltConfig($dir)))->load();

        self::assertFalse($config->enabled);
        self::assertSame('captcha', $config->fieldName);
        self::assertSame(10, $config->profiles['default']->challenge->cost);
        self::assertSame(300, $config->profiles['default']->challenge->expires);
        self::assertSame('default', $config->loginProfile);
    }

    public function testProjectFileReplacesThePackageDefaultsInsteadOfMergingWithThem(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/tomvondracek-altcha.yaml', "enabled: true\n");

        self::assertSame(['default'], array_keys((new AltchaConfigLoader($this->boltConfig($dir)))->load()->profiles));
    }

    public function testConfigIsLoadedOncePerLoader(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/tomvondracek-altcha.yaml', "field_name: first\n");
        $loader = new AltchaConfigLoader($this->boltConfig($dir));
        $first = $loader->load();

        file_put_contents($dir . '/tomvondracek-altcha.yaml', "field_name: second\n");

        self::assertSame($first, $loader->load());
        self::assertSame('first', $loader->load()->fieldName);
    }

    public function testListsAndEmptyFilesAreHandled(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/a.yaml', "x: [1, 2]\ny: { a: 1 }\n");
        file_put_contents($dir . '/b.yaml', "x: [3]\ny: { b: 2 }\n");
        file_put_contents($dir . '/empty.yaml', '');

        self::assertSame(
            [
                'x' => [3],
                'y' => [
                    'a' => 1,
                    'b' => 2,
                ],
            ],
            AltchaConfigLoader::parseFiles([$dir . '/a.yaml', $dir . '/empty.yaml', $dir . '/missing.yaml', $dir . '/b.yaml'])
        );
    }

    private function boltConfig(string $dir): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getPath')
            ->willReturn($dir);

        return $config;
    }

    /**
     * The package's defaults protect nothing, so they must not stand in for a file that is there.
     */
    public function testAProjectFileThatCantBeReadIsAnError(): void
    {
        $dir = $this->tempDir();
        $file = $dir . '/tomvondracek-altcha.yaml';
        file_put_contents($file, "bolt:\n  login: true\n");
        chmod($file, 0);
        if (is_readable($file)) {
            self::markTestSkipped('This user can read every file.');
        }

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('can\'t be read');

        (new AltchaConfigLoader($this->boltConfig($dir)))->load();
    }

    /**
     * As a failed upload leaves it.
     */
    #[TestWith([''])]
    #[TestWith(["# only comments\n"])]
    #[TestWith(["just text\n"])]
    public function testAProjectFileWithoutSettingsIsAnError(string $yaml): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/tomvondracek-altcha.yaml', $yaml);

        $this->expectException(InvalidConfigurationException::class);

        (new AltchaConfigLoader($this->boltConfig($dir)))->load();
    }

    /**
     * "Nothing is shown by default", also when the file says nothing about the widget.
     */
    public function testWithoutAWidgetMapTheShippedOneApplies(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/tomvondracek-altcha.yaml', "bolt:\n  login: true\n");
        $shipped = Yaml::parseFile(AltchaConfigLoader::defaultConfigFile());
        self::assertIsArray($shipped);

        $config = (new AltchaConfigLoader($this->boltConfig($dir)))->load();

        self::assertSame($shipped['widget'], $config->profiles['default']->widget);
    }

    public function testAWidgetMapIsUsedAsItIsWritten(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/tomvondracek-altcha.yaml', "widget:\n  display: standard\n");

        self::assertSame([
            'display' => 'standard',
        ], (new AltchaConfigLoader($this->boltConfig($dir)))->load()->profiles['default']->widget);
    }
}
