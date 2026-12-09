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

use Austral\NotifyBundle\Channel\PushChannelInterface;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

/**
 * Channel of Push sending the notifications of one class, keeping what it sends.
 */
final class RecordingChannel implements PushChannelInterface
{
  /**
   * @var list<array{notification: object, recipients: list<RecipientInterface>}>
   */
  public array $sent = [];

  /**
   * RecordingChannel constructor
   *
   * @param class-string              $class   class of the notifications sent
   * @param string                    $name
   * @param array<string, mixed>|null $payload result of normalize(), null: sent now
   * @param \Throwable|null           $failure thrown by send()
   * @param bool                      $result  result of send()
   */
  public function __construct(
    private readonly string $class = \stdClass::class,
    private readonly string $name = 'recording',
    private readonly ?array $payload = ['value' => 1],
    private readonly ?\Throwable $failure = null,
    private readonly bool $result = true,
  ) {
  }

  /**
   * {@inheritDoc}
   */
  public function getName(): string
  {
    return $this->name;
  }

  /**
   * {@inheritDoc}
   */
  public function supports(object $notification): bool
  {
    return $notification instanceof $this->class;
  }

  /**
   * {@inheritDoc}
   */
  public function send(object $notification, array $recipients): bool
  {
    if (null !== $this->failure)
    {
      throw $this->failure;
    }
    $this->sent[] = ['notification' => $notification, 'recipients' => $recipients];

    return $this->result;
  }

  /**
   * {@inheritDoc}
   */
  public function normalize(object $notification, array $recipients): ?array
  {
    return $this->payload;
  }

  /**
   * {@inheritDoc}
   */
  public function denormalize(array $payload): array
  {
    if (!isset($payload['value']))
    {
      throw new \InvalidArgumentException('No value.');
    }
    $notification = new \stdClass();
    $notification->value = $payload['value'];

    return [$notification, []];
  }
}
