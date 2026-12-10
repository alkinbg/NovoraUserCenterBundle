<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Recovery;

use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class RecoveryMailer
{
    public function __construct(
        private RecoverySettings $settings,
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
        private TranslatorInterface $translator,
    ) {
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
        $this->mailer->send($email);
    }
}
