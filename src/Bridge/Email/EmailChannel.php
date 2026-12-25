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

namespace Austral\NotifyBundle\Bridge\Email;

use Austral\EmailBundle\Model\EmailAttachmentFile;
use Austral\EmailBundle\Model\TemplateEmail;
use Austral\EmailBundle\Services\EmailDelivery;
use Austral\EmailBundle\Services\EmailSender;
use Austral\NotifyBundle\Channel\PushChannelInterface;

/**
 * Austral Email Channel (bridge with email-bundle, loaded when AustralEmailBundle is enabled).
 *
 * TemplateEmail of email-bundle, sent now by EmailSender::send($email, async: false): Push decides whether it is
 * sent now or by its worker. Queued with its key, language, entity (class and id, read again by the worker),
 * variables, HTML variables and attachments; an email with secret variables is never queued (sent now).
 *
 * In the worker, the email is given to the queue of email-bundle (EmailSenderMessage, async: true): when the transport
 * fails, Messenger tries this email again, without the other notifications of the PushMessage. Without a routing for
 * EmailSenderMessage, it is sent at once by the bus, once.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class EmailChannel implements PushChannelInterface
{
  public const string NAME = 'email';

  /**
   * @var \WeakMap<TemplateEmail, true> the emails read from a PushMessage, by the worker
   */
  private \WeakMap $queued;

  /**
   * EmailChannel constructor
   *
   * @param EmailSender   $sender
   * @param EmailDelivery $delivery entity of the email, read again by the worker
   */
  public function __construct(
    private readonly EmailSender $sender,
    private readonly EmailDelivery $delivery,
  ) {
    $this->queued = new \WeakMap();
  }

  /**
   * {@inheritDoc}
   */
  public function getName(): string
  {
    return self::NAME;
  }

  /**
   * {@inheritDoc}
   */
  public function supports(object $notification): bool
  {
    return $notification instanceof TemplateEmail;
  }

  /**
   * {@inheritDoc}
   */
  public function send(object $notification, array $recipients): bool
  {
    return $notification instanceof TemplateEmail && $this->sender->send($notification, async: isset($this->queued[$notification]));
  }

  /**
   * {@inheritDoc}
   */
  public function normalize(object $notification, array $recipients): ?array
  {
    if (!$notification instanceof TemplateEmail || [] !== $notification->getSecretVars())
    {
      return null;
    }
    $object = $notification->getObject();

    return [
      'keyname' => $notification->getKeyname(),
      'language' => $notification->getLanguage(),
      'objectClassname' => $object?->getEntityName(),
      'objectId' => $object?->getId(),
      'vars' => $notification->getVars(),
      'htmlVars' => $notification->getHtmlVars(),
      'attachments' => array_map(static fn (EmailAttachmentFile $attachment): array => $attachment->toArray(), $notification->getAttachments()),
    ];
  }

  /**
   * {@inheritDoc}
   */
  public function denormalize(array $payload): array
  {
    $keyname = $payload['keyname'] ?? null;
    if (!\is_string($keyname))
    {
      throw new \InvalidArgumentException('An email of the worker needs the key of its template.');
    }
    $email = TemplateEmail::create($keyname)
      ->language(\is_string($payload['language'] ?? null) ? $payload['language'] : null)
      ->object($this->delivery->findObject(
        \is_string($payload['objectClassname'] ?? null) ? $payload['objectClassname'] : null,
        \is_string($payload['objectId'] ?? null) ? $payload['objectId'] : null,
      ))
      ->vars(\is_array($payload['vars'] ?? null) ? $payload['vars'] : [])
      ->htmlVars(\is_array($payload['htmlVars'] ?? null) ? $payload['htmlVars'] : []);
    foreach (\is_array($payload['attachments'] ?? null) ? $payload['attachments'] : [] as $attachment)
    {
      $email->attach(EmailAttachmentFile::fromArray(\is_array($attachment) ? $attachment : []));
    }

    $this->queued[$email] = true;

    return [$email, []];
  }
}
