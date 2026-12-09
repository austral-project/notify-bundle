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

namespace Austral\NotifyBundle\Tests\Fixtures;

use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;

/**
 * Token factory of symfony/mercure keeping the grants and the claims of each token.
 */
final class RecordingTokenFactory implements TokenFactoryInterface
{
  /**
   * @var list<array{grants: list<Grant>, claims: array<array-key, mixed>}>
   */
  public array $tokens = [];

  /**
   * {@inheritDoc}
   */
  public function create(array $grants = [], array $additionalClaims = []): string
  {
    $this->tokens[] = ['grants' => array_values($grants), 'claims' => $additionalClaims];

    return 'token-'.\count($this->tokens);
  }
}
