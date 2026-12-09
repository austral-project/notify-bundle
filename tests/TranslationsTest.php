<?php

/*
 * This file is part of the Austral Notify Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Austral\NotifyBundle\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Translations of the bundle (domain "austral"): every key used by the code and the templates exists in English and
 * French.
 */
#[CoversNothing]
final class TranslationsTest extends TestCase
{
  /**
   * localeProvider
   *
   * @return iterable<string, array{string}>
   */
  public static function localeProvider(): iterable
  {
    yield 'en' => ['en'];
    yield 'fr' => ['fr'];
  }

  /**
   * testKeysOfTheCode
   *
   * @param string $locale
   *
   * @return void
   */
  #[DataProvider('localeProvider')]
  public function testKeysOfTheCode(string $locale): void
  {
    $translations = self::flatten(Yaml::parseFile(\dirname(__DIR__)."/translations/austral.{$locale}.yaml"));
    $keys = self::usedKeys();
    self::assertNotEmpty($keys);
    foreach ($keys as $key)
    {
      self::assertArrayHasKey($key, $translations, "{$key} ({$locale})");
      self::assertNotSame('', trim($translations[$key]), "{$key} ({$locale})");
    }
    self::assertArrayHasKey('configuration.categories.notify', $translations);
    self::assertArrayHasKey('configuration.descriptions.notify', $translations);
  }

  /**
   * testKeysOfTheScripts
   * The scripts of the bundle (assets) translate nothing: their texts are given by the server, in the template
   * parameter "mercure" (AdminMercureSubscriber) or in the template multi-user (data attributes), so their keys are
   * checked by testKeysOfTheCode.
   *
   * @return void
   */
  public function testKeysOfTheScripts(): void
  {
    $keys = self::usedKeys();
    foreach (['notify.deployment.start', 'notify.deployment.stop', 'notify.remove.message', 'notify.remove.back', 'notify.banner.close', 'notify.multi_user.open', 'notify.multi_user.count', 'notify.multi_user.unknown', 'notify.multi_user.close', 'notify.multi_user.title'] as $key)
    {
      self::assertContains($key, $keys);
    }
    $scripts = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__).'/assets', \FilesystemIterator::SKIP_DOTS));
    foreach ($scripts as $script)
    {
      if (str_ends_with((string) $script, '.js'))
      {
        self::assertDoesNotMatchRegularExpression("/['\"]notify\\.[a-z_]+\\./", (string) file_get_contents((string) $script), "{$script}: no key in the scripts");
      }
    }
  }

  /**
   * testSameKeys
   *
   * @return void
   */
  public function testSameKeys(): void
  {
    $directory = \dirname(__DIR__).'/translations';
    self::assertSame(
      array_keys(self::flatten(Yaml::parseFile("{$directory}/austral.en.yaml"))),
      array_keys(self::flatten(Yaml::parseFile("{$directory}/austral.fr.yaml"))),
    );
  }

  /**
   * usedKeys
   * The keys "notify.*" written in src/ and templates/.
   *
   * @return list<string>
   */
  private static function usedKeys(): array
  {
    $keys = [];
    $root = \dirname(__DIR__);
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src', \FilesystemIterator::SKIP_DOTS));
    foreach ([...iterator_to_array($files, false), ...glob($root.'/templates/*/*/*.twig') ?: []] as $file)
    {
      preg_match_all("/'(notify\\.[a-z_.]+)'/", (string) file_get_contents((string) $file), $matches);
      array_push($keys, ...$matches[1]);
    }

    return array_values(array_unique($keys));
  }

  /**
   * flatten
   *
   * @param mixed  $values
   * @param string $prefix
   *
   * @return array<string, string>
   */
  private static function flatten(mixed $values, string $prefix = ''): array
  {
    $flat = [];
    foreach (\is_array($values) ? $values : [] as $key => $value)
    {
      if (\is_array($value))
      {
        $flat += self::flatten($value, "{$prefix}{$key}.");
      }
      else
      {
        $flat["{$prefix}{$key}"] = (string) $value;
      }
    }

    return $flat;
  }
}
