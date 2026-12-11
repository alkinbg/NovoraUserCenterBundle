<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Recovery\RecoveryDelivery;
use Novora\UserCenterBundle\Recovery\RecoveryMailer;
use Novora\UserCenterBundle\Recovery\RecoveryRecipient;
use Novora\UserCenterBundle\Recovery\RecoverySettings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class RecoveryMailerTest extends TestCase
{
    public function testAnAsynchronousMailerCannotBeUsedAsRecoveryTransport(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $this->expectException(\TypeError::class);

        new RecoveryMailer(
            new RecoverySettings('https://accounts.example.test', 'security@example.test', 'app_login'),
            $mailer,
            $this->createStub(UrlGeneratorInterface::class),
            new Environment(new ArrayLoader([])),
            $this->createStub(TranslatorInterface::class),
        );
    }

    public function testNullTransportCannotDiscardRecoveryMailSilently(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RecoveryMailer(
            new RecoverySettings('https://accounts.example.test', 'security@example.test', 'app_login'),
            Transport::fromDsn('null://null'),
            $this->createStub(UrlGeneratorInterface::class),
            new Environment(new ArrayLoader([])),
            $this->createStub(TranslatorInterface::class),
        );
    }

    public function testLinkUsesConfiguredOriginAndStoredAddress(): void
    {
        $token = 'abcdefghijklmnopqrstABCDEFGHIJKLMNOPQRST';
        $settings = new RecoverySettings('https://accounts.example.test', 'security@example.test', 'app_login');
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::once())->method('generate')->with('novora_user_center_recovery_verify', ['token' => $token])->willReturn('/reset-password/verify?token='.$token);
        $twig = new Environment(new ArrayLoader([
            '@NovoraUserCenter/recovery/email.txt.twig' => '{{ reset_url }}',
            '@NovoraUserCenter/recovery/email.html.twig' => '<a href="{{ reset_url }}">Reset</a>',
        ]));
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('Reset your password');
        $mailer = $this->createMock(TransportInterface::class);
        $mailer->expects(self::once())->method('send')->with(self::callback(static function (Email $email) use ($token): bool {
            return 'verified@example.test' === $email->getTo()[0]->getAddress()
                && 'security@example.test' === $email->getFrom()[0]->getAddress()
                && 'https://accounts.example.test/reset-password/verify?token='.$token === $email->getTextBody()
                && str_contains((string) $email->getHtmlBody(), 'https://accounts.example.test/reset-password/verify?token='.$token);
        }))->willReturnCallback(static fn (Email $email): SentMessage => new SentMessage($email, Envelope::create($email)));
        $delivery = new RecoveryDelivery(
            new RecoveryRecipient(new InMemoryUser('viewer', null), 'verified@example.test'),
            new ResetPasswordToken($token, new \DateTimeImmutable('+1 hour'), time()),
        );
        (new RecoveryMailer($settings, $mailer, $urls, $twig, $translator))->send($delivery);
    }
}
