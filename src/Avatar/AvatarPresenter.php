<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Avatar;

use Novora\UserCenterBundle\Directory\UserRecord;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class AvatarPresenter
{
    public function __construct(
        public string $nameColumn,
        private UrlGeneratorInterface $urls,
        private ?LocalAvatarStore $local = null,
        private ?AvatarProviderInterface $provider = null,
        private ?GravatarProvider $gravatar = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function present(UserRecord $record): AvatarView
    {
        $name = $record->values[$this->nameColumn] ?? null;
        $parts = is_string($name) ? preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) : false;
        $initials = '?';
        if (false !== $parts && [] !== $parts) {
            $initials = mb_strtoupper(mb_substr($parts[0], 0, 1));
            if (count($parts) > 1) {
                $initials .= mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1));
            }
        }
        if ($this->local?->exists($record->id)) {
            return new AvatarView($initials, $this->urls->generate('novora_user_center_avatar_image', ['id' => $record->id]));
        }
        foreach ([$this->provider, $this->gravatar] as $provider) {
            if (null === $provider) {
                continue;
            }

            try {
                $url = $provider->url($record);
                if (null !== $url && $this->isSafeUrl($url)) {
                    return new AvatarView($initials, $url);
                }
            } catch (\Exception $exception) {
                $this->logger?->warning('Novora avatar provider unavailable.', ['exception_type' => $exception::class]);
            }
        }

        return new AvatarView($initials);
    }

    /** @param list<UserRecord> $records
     *
     * @return array<array-key, AvatarView>
     */
    public function page(array $records): array
    {
        $result = [];
        foreach ($records as $record) {
            $result[$record->id] = $this->present($record);
        }

        return $result;
    }

    private function isSafeUrl(string $url): bool
    {
        if ('' === $url || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return !str_starts_with($url, '//');
        }
        $parts = parse_url($url);

        return false !== $parts && 'https' === ($parts['scheme'] ?? null)
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
    }
}
