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

use Austral\NotifyBundle\AustralNotifyBundle;
use Austral\NotifyBundle\DependencyInjection\AustralNotifyExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;

/**
 * The bundle: modern structure (config/, templates/, translations/ and assets/ at the root of the package).
 */
#[CoversClass(AustralNotifyBundle::class)]
final class BundleTest extends TestCase
{
  /**
   * testBundleCanBeInstantiated
   *
   * @return void
   */
  public function testBundleCanBeInstantiated(): void
  {
    $bundle = new AustralNotifyBundle();
    self::assertInstanceOf(BundleInterface::class, $bundle);
    self::assertInstanceOf(AustralNotifyExtension::class, $bundle->getContainerExtension());
  }

  /**
   * testPath
   *
   * @return void
   */
  public function testPath(): void
  {
    $path = new AustralNotifyBundle()->getPath();
    self::assertSame(\dirname(__DIR__), $path);
    foreach (['config/services.yaml', 'config/routes.yaml', 'config/bridge/admin.yaml', 'config/bridge/email.yaml', 'translations/austral.en.yaml', 'translations/austral.fr.yaml', 'templates/admin/multi-user/multi-user.html.twig'] as $file)
    {
      self::assertFileExists("{$path}/{$file}");
    }
  }
}
