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

namespace Austral\NotifyBundle\Tests\Controller;

use Austral\NotifyBundle\Controller\DeploymentController;
use Austral\NotifyBundle\Deployment\Deployment;
use Austral\NotifyBundle\Tests\Fixtures\MercureFactory;
use Austral\NotifyBundle\Tests\Fixtures\RecordingHub;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * DeploymentController and its routes: POST only, key in a header compared with hash_equals().
 */
#[CoversClass(DeploymentController::class)]
final class DeploymentControllerTest extends TestCase
{
  private const string KEY = '0123456789abcdef0123456789abcdef';

  /**
   * actionProvider
   *
   * @return iterable<string, array{string}>
   */
  public static function actionProvider(): iterable
  {
    yield 'start' => ['start'];
    yield 'stop' => ['stop'];
  }

  /**
   * testNotFoundWithoutKey
   *
   * @param string $action
   *
   * @return void
   */
  #[DataProvider('actionProvider')]
  public function testNotFoundWithoutKey(string $action): void
  {
    $controller = new DeploymentController(new Deployment(new ArrayAdapter(), MercureFactory::create(), null));

    $this->expectException(NotFoundHttpException::class);
    $controller->{$action}($this->request(''));
  }

  /**
   * testNotFoundWithAShortKey
   * A key of less than Deployment::KEY_MIN_LENGTH characters is ignored: the routes are not found, even with this key.
   *
   * @param string $action
   *
   * @return void
   */
  #[DataProvider('actionProvider')]
  public function testNotFoundWithAShortKey(string $action): void
  {
    $controller = new DeploymentController(new Deployment(new ArrayAdapter(), MercureFactory::create(), 'secret'));

    $this->expectException(NotFoundHttpException::class);
    $controller->{$action}($this->request('secret'));
  }

  /**
   * testForbiddenWithAWrongKey
   *
   * @param string $action
   *
   * @return void
   */
  #[DataProvider('actionProvider')]
  public function testForbiddenWithAWrongKey(string $action): void
  {
    $cache = new ArrayAdapter();
    $hub = new RecordingHub();
    $controller = new DeploymentController(new Deployment($cache, MercureFactory::create($hub), self::KEY));

    foreach (['wrong', strrev(self::KEY), '', null] as $key)
    {
      $response = $controller->{$action}($this->request($key));
      self::assertInstanceOf(Response::class, $response);
      self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
      self::assertSame('{"status":"forbidden"}', $response->getContent());
    }
    self::assertSame([], $hub->updates);
    self::assertFalse($cache->hasItem(Deployment::CACHE_KEY));
  }

  /**
   * testStartAndStop
   *
   * @return void
   */
  public function testStartAndStop(): void
  {
    $cache = new ArrayAdapter();
    $hub = new RecordingHub();
    $deployment = new Deployment($cache, MercureFactory::create($hub), self::KEY);
    $controller = new DeploymentController($deployment);

    $response = $controller->start($this->request(self::KEY));
    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    self::assertSame('{"status":"deployment-start"}', $response->getContent());
    self::assertTrue($deployment->isStarted());
    self::assertTrue($cache->hasItem(Deployment::CACHE_KEY));

    $response = $controller->stop($this->request(self::KEY));
    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    self::assertSame('{"status":"deployment-stop"}', $response->getContent());
    self::assertFalse($deployment->isStarted());

    self::assertCount(2, $hub->updates);
    self::assertSame(['type' => 'deployment', 'status' => 'start'], json_decode($hub->updates[0]->getData(), true));
    self::assertSame(['type' => 'deployment', 'status' => 'stop'], json_decode($hub->updates[1]->getData(), true));
  }

  /**
   * testStateNotSaved
   *
   * @param string $action
   *
   * @return void
   */
  #[DataProvider('actionProvider')]
  public function testStateNotSaved(string $action): void
  {
    $pool = new ArrayAdapter();
    $cache = $this->createStub(CacheItemPoolInterface::class);
    $cache->method('getItem')->willReturn($pool->getItem(Deployment::CACHE_KEY));
    $cache->method('save')->willReturn(false);
    $cache->method('deleteItem')->willReturn(false);
    $controller = new DeploymentController(new Deployment($cache, MercureFactory::create(), self::KEY));

    $response = $controller->{$action}($this->request(self::KEY));
    self::assertInstanceOf(Response::class, $response);
    self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    self::assertSame('{"status":"error"}', $response->getContent());
  }

  /**
   * testPoolError
   * An exception of the cache pool: {"status": "error"}, without its message.
   *
   * @param string $action
   *
   * @return void
   */
  #[DataProvider('actionProvider')]
  public function testPoolError(string $action): void
  {
    $cache = $this->createStub(CacheItemPoolInterface::class);
    $cache->method('getItem')->willThrowException(new \RuntimeException('Redis down'));
    $cache->method('deleteItem')->willThrowException(new \RuntimeException('Redis down'));
    $controller = new DeploymentController(new Deployment($cache, MercureFactory::create(), self::KEY));

    $response = $controller->{$action}($this->request(self::KEY));
    self::assertInstanceOf(Response::class, $response);
    self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    self::assertSame('{"status":"error"}', $response->getContent());
  }

  /**
   * testRoutes
   *
   * @return void
   */
  public function testRoutes(): void
  {
    $routes = $this->routes();
    self::assertSame(['austral_notify_deployment_start', 'austral_notify_deployment_stop'], array_keys($routes->all()));

    $matcher = new UrlMatcher($routes, new RequestContext(method: 'POST'));
    foreach (['start', 'stop'] as $action)
    {
      $route = $matcher->match("/_austral/notify/deployment/{$action}");
      self::assertSame("austral_notify_deployment_{$action}", $route['_route']);
      self::assertSame(DeploymentController::class.'::'.$action, $route['_controller']);
      self::assertTrue(method_exists(DeploymentController::class, $action));
    }
  }

  /**
   * methodProvider
   *
   * @return iterable<string, array{string}>
   */
  public static function methodProvider(): iterable
  {
    yield 'GET' => ['GET'];
    yield 'PUT' => ['PUT'];
    yield 'DELETE' => ['DELETE'];
  }

  /**
   * testRoutesArePostOnly
   *
   * @param string $method
   *
   * @return void
   */
  #[DataProvider('methodProvider')]
  public function testRoutesArePostOnly(string $method): void
  {
    $matcher = new UrlMatcher($this->routes(), new RequestContext(method: $method));

    try
    {
      $matcher->match('/_austral/notify/deployment/start');
      self::fail("{$method} must not match.");
    }
    catch (MethodNotAllowedException $exception)
    {
      self::assertSame(['POST'], $exception->getAllowedMethods());
    }
  }

  /**
   * request
   *
   * @param string|null $key header X-Austral-Deployment-Key
   *
   * @return Request
   */
  private function request(?string $key): Request
  {
    $request = Request::create('https://example.com/_austral/notify/deployment/start', 'POST');
    if (null !== $key)
    {
      $request->headers->set(DeploymentController::KEY_HEADER, $key);
    }

    return $request;
  }

  /**
   * routes
   *
   * @return RouteCollection config/routes.yaml
   */
  private function routes(): RouteCollection
  {
    return new YamlFileLoader(new FileLocator(\dirname(__DIR__, 2).'/config'))->load('routes.yaml');
  }
}
