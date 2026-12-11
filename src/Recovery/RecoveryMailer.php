<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class RecoveryMailer
{
    public function __construct(
        private RecoverySettings $settings,
        private TransportInterface $transport,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
        private TranslatorInterface $translator,
    ) {
        if ($transport instanceof NullTransport) {
            throw new \InvalidArgumentException('Recovery requires a real synchronous delivery transport, not null://.');
        }
    }

    public function send(#[\SensitiveParameter] RecoveryDelivery $delivery): void
    {
        $path = $this->settings->localPath($this->urls->generate('novora_user_center_recovery_verify', [
            'token' => $delivery->token->getToken(),
        ]));
        $context = [
            'reset_url' => $this->settings->publicOrigin.$path,
            'expires_at' => $delivery->token->getExpiresAt(),
            'locale' => $this->settings->locale,
        ];
        $email = (new Email())
            ->from($this->settings->sender)
            ->to($delivery->recipient->email)
            ->subject($this->translator->trans('recovery.email.subject', domain: 'NovoraUserCenter', locale: $this->settings->locale))
            ->text($this->twig->render('@NovoraUserCenter/recovery/email.txt.twig', $context))
            ->html($this->twig->render('@NovoraUserCenter/recovery/email.html.twig', $context));
        // A rejected MessageEvent returns null: do not acknowledge the outbox.
        if (null === $this->transport->send($email)) {
            throw new \RuntimeException('Recovery mail was not accepted by its synchronous transport.');
        }
    }
}
