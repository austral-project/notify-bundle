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

namespace Austral\NotifyBundle\Controller;

use Austral\NotifyBundle\Deployment\Deployment;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Austral Deployment Controller.
 *
 * Routes of the deployment script (config/routes.yaml, POST): the key of AUSTRAL_NOTIFY_DEPLOYMENT_KEY in the
 * header "X-Austral-Deployment-Key", compared with hash_equals(). Without a key in the environment, or with a key of
 * less than Deployment::KEY_MIN_LENGTH characters, the routes are not found (404); a wrong key is refused (403).
 *
 *   curl -X POST -H "X-Austral-Deployment-Key: $KEY" https://example.com/_austral/notify/deployment/start
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class DeploymentController
{
  public const string KEY_HEADER = 'X-Austral-Deployment-Key';

  /**
   * DeploymentController constructor
   *
   * @param Deployment $deployment
   */
  public function __construct(private readonly Deployment $deployment)
  {
  }

  /**
   * start
   * Not found (NotFoundHttpException of execute()) when no valid key is set in the environment.
   *
   * @param Request $request
   *
   * @return JsonResponse
   */
  public function start(Request $request): JsonResponse
  {
    return $this->execute($request, Deployment::STATUS_START);
  }

  /**
   * stop
   * Not found (NotFoundHttpException of execute()) when no valid key is set in the environment.
   *
   * @param Request $request
   *
   * @return JsonResponse
   */
  public function stop(Request $request): JsonResponse
  {
    return $this->execute($request, Deployment::STATUS_STOP);
  }

  /**
   * execute
   *
   * @param Request $request
   * @param string  $status
   *
   * @return JsonResponse
   *
   * @throws NotFoundHttpException when no valid key is set in the environment
   */
  private function execute(Request $request, string $status): JsonResponse
  {
    if (!$this->deployment->isEnabled())
    {
      throw new NotFoundHttpException();
    }
    if (!$this->deployment->isKeyValid($request->headers->get(self::KEY_HEADER)))
    {
      return new JsonResponse(['status' => 'forbidden'], Response::HTTP_FORBIDDEN);
    }
    $done = Deployment::STATUS_START === $status ? $this->deployment->start() : $this->deployment->stop();

    return new JsonResponse(['status' => $done ? "deployment-{$status}" : 'error'], $done ? Response::HTTP_OK : Response::HTTP_INTERNAL_SERVER_ERROR);
  }
}
