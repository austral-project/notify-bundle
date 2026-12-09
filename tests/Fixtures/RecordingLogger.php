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

use Psr\Log\AbstractLogger;

/**
 * Logger keeping its records.
 */
final class RecordingLogger extends AbstractLogger
{
  /**
   * @var list<array{level: mixed, message: string, context: array<array-key, mixed>}>
   */
  public array $records = [];

  /**
   * {@inheritDoc}
   */
  public function log($level, \Stringable|string $message, array $context = []): void
  {
    $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
  }

  /**
   * levels
   *
   * @return list<mixed>
   */
  public function levels(): array
  {
    return array_column($this->records, 'level');
  }
}
