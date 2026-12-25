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

namespace Austral\NotifyBundle\Tests\Bridge\Email;

use Austral\Contracts\Entity\EntityInterface;
use Austral\EmailBundle\Entity\Interfaces\EmailTemplateInterface;
use Austral\EmailBundle\EntityManager\EmailHistoryEntityManager;
use Austral\EmailBundle\EntityManager\EmailTemplateEntityManager;
use Austral\EmailBundle\Message\EmailSenderMessage;
use Austral\EmailBundle\Model\EmailAttachmentFile;
use Austral\EmailBundle\Model\TemplateEmail;
use Austral\EmailBundle\Services\EmailDelivery;
use Austral\EmailBundle\Services\EmailRenderer;
use Austral\EmailBundle\Services\EmailSender;
use Austral\NotifyBundle\Bridge\Email\EmailChannel;
use Austral\NotifyBundle\Tests\Fixtures\RecordingLogger;
use Austral\ToolsBundle\Services\ServicesStatusChecker;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Notifier\Message\SmsMessage;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * EmailChannel (bridge with email-bundle): TemplateEmail sent now by EmailSender, queued with scalar values only, given
 * to the queue of email-bundle by the worker.
 */
#[CoversClass(EmailChannel::class)]
final class EmailChannelTest extends TestCase
{
  /**
   * testSupports
   *
   * @return void
   */
  public function testSupports(): void
  {
    $channel = $this->channel();
    self::assertSame('email', $channel->getName());
    self::assertTrue($channel->supports(TemplateEmail::create('contact')));
    self::assertFalse($channel->supports(new SmsMessage('+33600000000', 'Hello')));
  }

  /**
   * testSendIsSynchronous
   * EmailSender::send($email, async: false): never queued by email-bundle, Push decides.
   *
   * @return void
   */
  public function testSendIsSynchronous(): void
  {
    $template = $this->createStub(EmailTemplateInterface::class);
    $template->method('getKeyname')->willReturn('contact');
    $template->method('getIsEnabled')->willReturn(true);
    $template->method('getVars')->willReturn([]);
    $templates = $this->createMock(EmailTemplateEntityManager::class);
    $templates->expects(self::once())->method('retrieveByKeyname')->with('contact')->willReturn($template);
    $bus = $this->createMock(MessageBusInterface::class);
    $bus->expects(self::never())->method('dispatch');
    $statusChecker = $this->createStub(ServicesStatusChecker::class);
    $statusChecker->method('getServiceIsRunByCommand')->willReturn(true);
    $logger = new RecordingLogger();
    $delivery = $this->delivery(logger: $logger);

    $channel = new EmailChannel($this->sender($templates, $delivery, $statusChecker, $bus), $delivery);
    // The template stub has no translation: the delivery fails and logs it, the bus is never used
    self::assertFalse($channel->send(TemplateEmail::create('contact'), []));
    self::assertSame([LogLevel::ERROR], $logger->levels());
    self::assertSame('contact', $logger->records[0]['context']['keyname']);
  }

  /**
   * testTheWorkerGivesTheEmailToTheQueueOfEmailBundle
   * One email by notification: its message is tried again by Messenger when the transport fails, it is not sent here.
   *
   * @return void
   */
  public function testTheWorkerGivesTheEmailToTheQueueOfEmailBundle(): void
  {
    $template = $this->createStub(EmailTemplateInterface::class);
    $template->method('getKeyname')->willReturn('contact');
    $template->method('getIsEnabled')->willReturn(true);
    $template->method('getVars')->willReturn([]);
    $templates = $this->createStub(EmailTemplateEntityManager::class);
    $templates->method('retrieveByKeyname')->willReturn($template);
    $statusChecker = $this->createStub(ServicesStatusChecker::class);
    $statusChecker->method('getServiceIsRunByCommand')->willReturn(true);
    $messages = [];
    $bus = $this->createStub(MessageBusInterface::class);
    $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$messages): Envelope {
      $messages[] = $message;

      return new Envelope($message);
    });
    $mailer = $this->createMock(MailerInterface::class);
    $mailer->expects(self::never())->method('send');
    $delivery = $this->delivery(mailer: $mailer);
    $channel = new EmailChannel($this->sender($templates, $delivery, $statusChecker, $bus), $delivery);

    $payload = $channel->normalize(TemplateEmail::create('contact')->language('fr'), []);
    self::assertNotNull($payload);
    [$email, $recipients] = $channel->denormalize($payload);

    self::assertTrue($channel->send($email, $recipients));
    self::assertCount(1, $messages);
    self::assertInstanceOf(EmailSenderMessage::class, $messages[0]);
    self::assertSame('contact', $messages[0]->getEmailTemplateKeyname());
  }

  /**
   * testSendWithoutTemplate
   *
   * @return void
   */
  public function testSendWithoutTemplate(): void
  {
    $templates = $this->createMock(EmailTemplateEntityManager::class);
    $templates->expects(self::once())->method('retrieveByKeyname')->with('contact')->willReturn(null);
    $delivery = $this->delivery();
    $channel = new EmailChannel($this->sender($templates, $delivery), $delivery);

    self::assertFalse($channel->send(TemplateEmail::create('contact'), []));
    self::assertFalse($channel->send(new SmsMessage('+33600000000', 'Hello'), []));
  }

  /**
   * testRoundTrip
   *
   * @return void
   */
  public function testRoundTrip(): void
  {
    $entity = $this->createStub(EntityInterface::class);
    $entity->method('getId')->willReturn('12');
    $entity->method('getEntityName')->willReturn($entity::class);
    $entityManager = $this->createMock(EntityManagerInterface::class);
    $entityManager->expects(self::once())->method('find')->with($entity::class, '12')->willReturn($entity);
    $channel = $this->channel($this->delivery($entityManager));

    $email = TemplateEmail::create('contact')
      ->language('fr')
      ->object($entity)
      ->vars(['name' => 'Ada', 'order' => ['id' => 12]])
      ->htmlVars(['signature' => '<b>Austral</b>'])
      ->attach('/tmp/invoice.pdf', 'invoice.pdf', 'application/pdf');

    $payload = $channel->normalize($email, []);
    self::assertSame([
      'keyname' => 'contact',
      'language' => 'fr',
      'objectClassname' => $entity::class,
      'objectId' => '12',
      'vars' => ['name' => 'Ada', 'order.id' => '12'],
      'htmlVars' => ['signature' => '<b>Austral</b>'],
      'attachments' => [['path' => '/tmp/invoice.pdf', 'name' => 'invoice.pdf', 'mimeType' => 'application/pdf']],
    ], $payload);
    self::assertSame($payload, json_decode(json_encode($payload, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR), 'Scalar values only');

    [$copy, $recipients] = $channel->denormalize($payload);
    self::assertSame([], $recipients);
    self::assertInstanceOf(TemplateEmail::class, $copy);
    self::assertSame('contact', $copy->getKeyname());
    self::assertSame('fr', $copy->getLanguage());
    self::assertSame($entity, $copy->getObject());
    self::assertSame($email->getVars(), $copy->getVars());
    self::assertSame($email->getHtmlVars(), $copy->getHtmlVars());
    self::assertEquals([new EmailAttachmentFile('/tmp/invoice.pdf', 'invoice.pdf', 'application/pdf')], $copy->getAttachments());
  }

  /**
   * testRoundTripWithoutEntity
   *
   * @return void
   */
  public function testRoundTripWithoutEntity(): void
  {
    $entityManager = $this->createMock(EntityManagerInterface::class);
    $entityManager->expects(self::never())->method('find');
    $channel = $this->channel($this->delivery($entityManager));

    $payload = $channel->normalize(TemplateEmail::create('contact'), []);
    self::assertNotNull($payload);
    self::assertNull($payload['objectClassname']);
    self::assertNull($payload['objectId']);
    [$copy] = $channel->denormalize($payload);
    self::assertInstanceOf(TemplateEmail::class, $copy);
    self::assertNull($copy->getObject());
    self::assertNull($copy->getLanguage());
  }

  /**
   * testNotQueued
   *
   * @return void
   */
  public function testNotQueued(): void
  {
    $channel = $this->channel();
    self::assertNull($channel->normalize(TemplateEmail::create('contact')->secretVars(['password' => 'secret']), []), 'Secret variables: sent now');
    self::assertNull($channel->normalize(new SmsMessage('+33600000000', 'Hello'), []));
  }

  /**
   * invalidPayloadProvider
   *
   * @return iterable<string, array{array<string, mixed>, class-string<\Throwable>}>
   */
  public static function invalidPayloadProvider(): iterable
  {
    yield 'no key' => [['language' => 'fr'], \InvalidArgumentException::class];
    yield 'empty key' => [['keyname' => ''], \InvalidArgumentException::class];
    yield 'attachment without path' => [['keyname' => 'contact', 'attachments' => [['name' => 'invoice.pdf']]], \InvalidArgumentException::class];
  }

  /**
   * testDenormalizeInvalidPayload
   *
   * @param array<string, mixed>     $payload
   * @param class-string<\Throwable> $exception
   *
   * @return void
   */
  #[DataProvider('invalidPayloadProvider')]
  public function testDenormalizeInvalidPayload(array $payload, string $exception): void
  {
    $this->expectException($exception);
    $this->channel()->denormalize($payload);
  }

  /**
   * channel
   *
   * @param EmailDelivery|null $delivery
   *
   * @return EmailChannel
   */
  private function channel(?EmailDelivery $delivery = null): EmailChannel
  {
    $delivery ??= $this->delivery();

    return new EmailChannel($this->sender($this->createStub(EmailTemplateEntityManager::class), $delivery), $delivery);
  }

  /**
   * delivery
   *
   * @param EntityManagerInterface|null $entityManager
   * @param RecordingLogger|null        $logger
   * @param MailerInterface|null        $mailer
   *
   * @return EmailDelivery
   */
  private function delivery(?EntityManagerInterface $entityManager = null, ?RecordingLogger $logger = null, ?MailerInterface $mailer = null): EmailDelivery
  {
    return new EmailDelivery(
      $mailer ?? $this->createStub(MailerInterface::class),
      $this->renderer(),
      $this->createStub(EmailHistoryEntityManager::class),
      $entityManager ?? $this->createStub(EntityManagerInterface::class),
      true,
      $logger,
    );
  }

  /**
   * sender
   * EmailSender of email-bundle: asynchronous by default, without history, a missing template is not created.
   *
   * @param EmailTemplateEntityManager $templates
   * @param EmailDelivery              $delivery
   * @param ServicesStatusChecker|null $statusChecker
   * @param MessageBusInterface|null   $bus
   *
   * @return EmailSender
   */
  private function sender(EmailTemplateEntityManager $templates, EmailDelivery $delivery, ?ServicesStatusChecker $statusChecker = null, ?MessageBusInterface $bus = null): EmailSender
  {
    return new EmailSender(
      $templates,
      $this->createStub(EmailHistoryEntityManager::class),
      $delivery,
      $this->renderer(),
      $statusChecker ?? $this->createStub(ServicesStatusChecker::class),
      new RequestStack(),
      'fr',
      async: true,
      createNotExist: false,
      historyEnabled: false,
      bus: $bus,
    );
  }

  /**
   * renderer
   *
   * @return EmailRenderer
   */
  private function renderer(): EmailRenderer
  {
    return new EmailRenderer(new Environment(new ArrayLoader()), new EventDispatcher());
  }
}
