<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\DependencyInjection;

use Composer\InstalledVersions;
use Novora\UserCenterBundle\Account\AccountActions;
use Novora\UserCenterBundle\Account\AccountActionVoter;
use Novora\UserCenterBundle\Account\SwitchRequestGuard;
use Novora\UserCenterBundle\Activity\ActivityConfiguration;
use Novora\UserCenterBundle\Activity\ActivityListener;
use Novora\UserCenterBundle\Activity\ActivityReader;
use Novora\UserCenterBundle\Activity\ActivitySchema;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Avatar\AvatarAccountController;
use Novora\UserCenterBundle\Avatar\AvatarImageProcessor;
use Novora\UserCenterBundle\Avatar\AvatarPresenter;
use Novora\UserCenterBundle\Avatar\GravatarProvider;
use Novora\UserCenterBundle\Avatar\LocalAvatarStore;
use Novora\UserCenterBundle\Command\ActivityMaintenanceCommand;
use Novora\UserCenterBundle\Command\RecoveryOutboxCommand;
use Novora\UserCenterBundle\Command\RiskMaintenanceCommand;
use Novora\UserCenterBundle\Command\SessionMaintenanceCommand;
use Novora\UserCenterBundle\Controller\AvatarImageController;
use Novora\UserCenterBundle\Controller\DirectoryController;
use Novora\UserCenterBundle\Controller\EditController;
use Novora\UserCenterBundle\Controller\LifecycleController;
use Novora\UserCenterBundle\Controller\SwitchController;
use Novora\UserCenterBundle\Directory\DirectoryAccess;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DoctrineUserDirectory;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Lifecycle\LifecycleActions;
use Novora\UserCenterBundle\Lifecycle\LifecycleActivityRecorder;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;
use Novora\UserCenterBundle\Lifecycle\LifecycleVoter;
use Novora\UserCenterBundle\Password\PasswordActivityRecorder;
use Novora\UserCenterBundle\Password\PasswordChangeController;
use Novora\UserCenterBundle\Password\PasswordPolicy;
use Novora\UserCenterBundle\Recovery\RecoveryController;
use Novora\UserCenterBundle\Recovery\RecoveryDeliveryCipher;
use Novora\UserCenterBundle\Recovery\RecoveryDeliveryWorker;
use Novora\UserCenterBundle\Recovery\RecoveryMailer;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxSchema;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxStore;
use Novora\UserCenterBundle\Recovery\RecoveryPersistence;
use Novora\UserCenterBundle\Recovery\RecoveryRequestHandler;
use Novora\UserCenterBundle\Recovery\RecoveryService;
use Novora\UserCenterBundle\Recovery\RecoverySettings;
use Novora\UserCenterBundle\Recovery\SymfonyCastsRecoveryTokenStore;
use Novora\UserCenterBundle\Risk\ImpossibleTravelDetector;
use Novora\UserCenterBundle\Risk\NewContextDetector;
use Novora\UserCenterBundle\Risk\RiskConfiguration;
use Novora\UserCenterBundle\Risk\RiskContext;
use Novora\UserCenterBundle\Risk\RiskEventType;
use Novora\UserCenterBundle\Risk\RiskKeys;
use Novora\UserCenterBundle\Risk\RiskListener;
use Novora\UserCenterBundle\Risk\RiskMonitor;
use Novora\UserCenterBundle\Risk\RiskSchema;
use Novora\UserCenterBundle\Risk\RiskScope;
use Novora\UserCenterBundle\Risk\RiskStore;
use Novora\UserCenterBundle\Risk\ThresholdDetector;
use Novora\UserCenterBundle\Security\PrivateResponseListener;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterAccess;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterController;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterReader;
use Novora\UserCenterBundle\Session\SessionAdminAccess;
use Novora\UserCenterBundle\Session\SessionConfiguration;
use Novora\UserCenterBundle\Session\SessionController;
use Novora\UserCenterBundle\Session\SessionGuard;
use Novora\UserCenterBundle\Session\SessionRevocationRecorder;
use Novora\UserCenterBundle\Session\SessionSchema;
use Novora\UserCenterBundle\Session\SessionStore;
use Symfony\Component\DependencyInjection\Loader\Configurator\ReferenceConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\SecurityEvents;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/** @internal */
final class ServiceRegistration
{
    /** @param array<string, mixed> $config */
    public function register(ServicesConfigurator $services, array $config): void
    {
        $this->registerDirectory($services, $config);
        $services->set(PrivateResponseListener::class)
            ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'priority' => -256]);
        $this->registerAccountActions($services, $config);
        $activityReader = $this->registerActivity($services, $config['activity']);
        $sessionAdmin = $this->registerSessions($services, $config['sessions'], $activityReader);
        $this->registerPassword($services, $config['password'], $config['activity'], $activityReader);
        $riskListener = $this->registerRisk($services, $config['risk']);
        $this->registerRecovery($services, $config['recovery'], $riskListener);
        $avatarPresenter = $this->registerAvatar($services, $config['avatar'], $config['columns']);
        $this->registerLifecycle($services, $config['lifecycle'], $config['activity'], $activityReader);
        $centerAccess = $this->registerSecurityCenter($services, $config['security_center'], $sessionAdmin, $activityReader, $riskListener);
        $services->set(DirectoryController::class)
            ->args([new ReferenceConfigurator(UserDirectoryInterface::class), new ReferenceConfigurator('novora_user_center.configuration'), new ReferenceConfigurator('security.authorization_checker'), new ReferenceConfigurator('twig'), new ReferenceConfigurator(DirectoryAccess::class), new ReferenceConfigurator(AccountActions::class), $activityReader, $avatarPresenter, new ReferenceConfigurator(LifecycleActions::class), $sessionAdmin, $centerAccess])
            ->tag('controller.service_arguments');
    }

    /** @param array<string, mixed> $config */
    private function registerDirectory(ServicesConfigurator $services, array $config): void
    {
        if (null === $config['adapter'] && (null === $config['user_class'] || '' === $config['user_class'])) {
            throw new \InvalidArgumentException('Configure novora_user_center.user_class or a custom adapter.');
        }
        // Validate configuration before any request can reach the directory.
        new DirectoryConfiguration($config['access_role'], $config['columns'], $config['page_size'], $config['status_column'], $config['design']['layout'], $config['design']['theme'], $config['design']['title'], $config['keyset_pagination']);
        $services->set('novora_user_center.configuration', DirectoryConfiguration::class)
            ->args([$config['access_role'], $config['columns'], $config['page_size'], $config['status_column'], $config['design']['layout'], $config['design']['theme'], $config['design']['title'], $config['keyset_pagination']]);
        $services->set(DirectoryAccess::class)
            ->args([new ReferenceConfigurator('novora_user_center.configuration'), new ReferenceConfigurator('security.authorization_checker')]);
        if (null === $config['adapter']) {
            $services->set('novora_user_center.directory.doctrine', DoctrineUserDirectory::class)
                ->args([new ReferenceConfigurator('doctrine'), $config['user_class'], new ReferenceConfigurator('novora_user_center.configuration')]);
            $services->alias(UserDirectoryInterface::class, 'novora_user_center.directory.doctrine');
        } else {
            $services->alias(UserDirectoryInterface::class, $config['adapter']);
        }
    }

    /** @param array<string, mixed> $config */
    private function registerAccountActions(ServicesConfigurator $services, array $config): void
    {
        $editor = $config['editing']['handler'];
        $switchAdapter = $config['impersonation']['adapter'];
        $landingRoute = $config['impersonation']['landing_route'];
        if (null !== $switchAdapter && (!$this->supportsNativeImpersonation() || !is_string($landingRoute) || '' === $landingRoute)) {
            throw new \InvalidArgumentException('Novora impersonation requires Symfony 8.2+ and a landing route.');
        }
        $editorRef = null === $editor ? null : new ReferenceConfigurator($editor);
        $switchRef = null === $switchAdapter ? null : new ReferenceConfigurator($switchAdapter);
        $services->set(AccountActions::class)
            ->args([new ReferenceConfigurator(DirectoryAccess::class), new ReferenceConfigurator('security.authorization_checker'), new ReferenceConfigurator('security.token_storage'), $editorRef, $switchRef]);
        $services->set(AccountActionVoter::class)
            ->args([new ReferenceConfigurator('novora_user_center.configuration'), new ReferenceConfigurator('security.access.decision_manager'), $editorRef, $switchRef])
            ->tag('security.voter');
        $services->set(EditController::class)
            ->args([new ReferenceConfigurator(UserDirectoryInterface::class), new ReferenceConfigurator('novora_user_center.configuration'), new ReferenceConfigurator(AccountActions::class), new ReferenceConfigurator('twig'), $editorRef, null === $editor ? null : new ReferenceConfigurator('security.csrf.token_manager')])
            ->tag('controller.service_arguments');
        $services->set(SwitchController::class)->tag('controller.service_arguments');
        if (null !== $switchAdapter) {
            $services->set(SwitchRequestGuard::class)
                ->args([new ReferenceConfigurator('security.firewall.map'), new ReferenceConfigurator('router'), $landingRoute])
                ->autoconfigure();
        }
    }

    /** @param array<string, mixed> $activity */
    private function registerActivity(ServicesConfigurator $services, array $activity): ?ReferenceConfigurator
    {
        $activityReader = null;
        if (null !== $activity['identity_resolver']) {
            if (!is_string($activity['source']) || !is_string($activity['identity_resolver']) || '' === $activity['identity_resolver']
                || !is_string($activity['connection']) || '' === $activity['connection']) {
                throw new \InvalidArgumentException('Activity requires a source, an identity resolver and an explicit DBAL connection service.');
            }
            $settings = new ActivityConfiguration($activity['source'], $activity['firewalls'], $activity['online_window'], $activity['write_interval'], $activity['retention_days'], $activity['history_limit']);
            $services->set(ActivityConfiguration::class)
                ->args([$settings->source, $settings->firewalls, $settings->onlineWindow, $settings->writeInterval, $settings->retentionDays, $settings->historyLimit]);
            $services->set(ActivitySchema::class)->args([new ReferenceConfigurator($activity['connection'])]);
            $services->set(ActivityStore::class)->args([new ReferenceConfigurator($activity['connection']), new ReferenceConfigurator(ActivityConfiguration::class)]);
            $services->set(ActivityReader::class)->args([new ReferenceConfigurator(ActivityStore::class), new ReferenceConfigurator(ActivityConfiguration::class), new ReferenceConfigurator(UserDirectoryInterface::class), (new ReferenceConfigurator('logger'))->nullOnInvalid()]);
            $services->set(ActivityMaintenanceCommand::class)
                ->args([new ReferenceConfigurator(ActivitySchema::class), new ReferenceConfigurator(ActivityStore::class)])
                ->tag('console.command');
            $listener = $services->set(ActivityListener::class)
                ->args([new ReferenceConfigurator(ActivityStore::class), new ReferenceConfigurator(ActivityConfiguration::class), new ReferenceConfigurator($activity['identity_resolver']), new ReferenceConfigurator('security.token_storage'), new ReferenceConfigurator('security.authentication.trust_resolver'), new ReferenceConfigurator('security.firewall.map'), (new ReferenceConfigurator('logger'))->nullOnInvalid()])
                ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'response', 'priority' => 8])
                ->tag('kernel.event_listener', ['event' => SecurityEvents::SWITCH_USER, 'method' => 'switched']);
            foreach ($settings->firewalls as $firewall) {
                $dispatcher = 'security.event_dispatcher.'.$firewall;
                $listener
                    ->tag('kernel.event_listener', ['event' => LoginSuccessEvent::class, 'method' => 'loginSucceeded', 'priority' => -128, 'dispatcher' => $dispatcher])
                    ->tag('kernel.event_listener', ['event' => LoginFailureEvent::class, 'method' => 'loginFailed', 'dispatcher' => $dispatcher])
                    ->tag('kernel.event_listener', ['event' => LogoutEvent::class, 'method' => 'logout', 'dispatcher' => $dispatcher]);
            }
            $activityReader = new ReferenceConfigurator(ActivityReader::class);
        }

        return $activityReader;
    }

    /** @param array<string, mixed> $sessions */
    private function registerSessions(ServicesConfigurator $services, array $sessions, ?ReferenceConfigurator $activityReader): ?ReferenceConfigurator
    {
        $sessionAdmin = null;
        if (null !== $sessions['identity_resolver']) {
            foreach (['identity_resolver', 'connection', 'source', 'firewall', 'login_route'] as $key) {
                if (!is_string($sessions[$key]) || '' === trim($sessions[$key])) {
                    throw new \InvalidArgumentException('Managed sessions require a non-empty '.$key.' setting.');
                }
            }
            $policy = $sessions['admin_policy'];
            if (null !== $policy && (!is_string($policy) || '' === trim($policy))) {
                throw new \InvalidArgumentException('Invalid session administration policy.');
            }
            $sessionSettings = new SessionConfiguration($sessions['source'], $sessions['firewall'], $sessions['idle_timeout'], $sessions['maximum_lifetime'], $sessions['write_interval'], $sessions['list_limit']);
            $services->set(SessionConfiguration::class)
                ->args([$sessionSettings->source, $sessionSettings->firewall, $sessionSettings->idleTimeout, $sessionSettings->maximumLifetime, $sessionSettings->writeInterval, $sessionSettings->listLimit]);
            $services->set(SessionSchema::class)->args([new ReferenceConfigurator($sessions['connection'])]);
            $services->set(SessionStore::class)->args([new ReferenceConfigurator($sessions['connection']), new ReferenceConfigurator(SessionConfiguration::class)]);
            $services->set(SessionMaintenanceCommand::class)
                ->args([new ReferenceConfigurator(SessionSchema::class), new ReferenceConfigurator(SessionStore::class)])->tag('console.command');
            $services->set(SessionGuard::class)
                ->args([new ReferenceConfigurator(SessionConfiguration::class), new ReferenceConfigurator(SessionStore::class), new ReferenceConfigurator($sessions['identity_resolver']), new ReferenceConfigurator('security.firewall.map'), new ReferenceConfigurator('security.token_storage'), new ReferenceConfigurator('security.authentication.trust_resolver'), new ReferenceConfigurator('router'), $sessions['login_route'], (new ReferenceConfigurator('logger'))->nullOnInvalid()])
                ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'beforeFirewall', 'priority' => 10])
                ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'afterFirewall', 'priority' => 0])
                ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'response', 'priority' => 9])
                ->tag('kernel.event_listener', ['event' => LoginSuccessEvent::class, 'method' => 'loginSucceeded', 'priority' => -64, 'dispatcher' => 'security.event_dispatcher.'.$sessionSettings->firewall])
                ->tag('kernel.event_listener', ['event' => LogoutEvent::class, 'method' => 'logout', 'priority' => 64, 'dispatcher' => 'security.event_dispatcher.'.$sessionSettings->firewall])
                ->tag('kernel.event_listener', ['event' => SecurityEvents::SWITCH_USER, 'method' => 'switched', 'priority' => 64]);
            $services->set(SessionAdminAccess::class)
                ->args([new ReferenceConfigurator(AccountActions::class), new ReferenceConfigurator('security.authorization_checker'), null === $policy ? null : new ReferenceConfigurator($policy)]);
            $sessionAdmin = new ReferenceConfigurator(SessionAdminAccess::class);
            $services->set(SessionRevocationRecorder::class)
                ->args([null === $activityReader ? null : new ReferenceConfigurator(ActivityStore::class), (new ReferenceConfigurator('logger'))->nullOnInvalid()]);
            $services->set(SessionController::class)
                ->args([new ReferenceConfigurator('novora_user_center.configuration'), new ReferenceConfigurator(SessionConfiguration::class), new ReferenceConfigurator(SessionGuard::class), new ReferenceConfigurator(SessionStore::class), new ReferenceConfigurator($sessions['identity_resolver']), $sessionAdmin, new ReferenceConfigurator(SessionRevocationRecorder::class), new ReferenceConfigurator(UserDirectoryInterface::class), new ReferenceConfigurator(AccountActions::class), new ReferenceConfigurator('security.authorization_checker'), new ReferenceConfigurator('security.csrf.token_manager'), new ReferenceConfigurator('router'), new ReferenceConfigurator('twig')])
                ->tag('controller.service_arguments');
        }

        return $sessionAdmin;
    }

    /**
     * @param array<string, mixed> $password
     * @param array<string, mixed> $activity
     */
    private function registerPassword(ServicesConfigurator $services, array $password, array $activity, ?ReferenceConfigurator $activityReader): void
    {
        if ($password['min_length'] > $password['max_length']) {
            throw new \InvalidArgumentException('Password minimum length cannot exceed maximum length.');
        }
        $additional = $password['additional_constraints'];
        $services->set(PasswordPolicy::class)
            ->args([$password['min_length'], $password['max_length'], $password['min_strength'], $password['check_compromised'], null === $additional ? null : new ReferenceConfigurator($additional)]);
        $services->set(PasswordActivityRecorder::class)
            ->args([null === $activityReader ? null : new ReferenceConfigurator(ActivityStore::class), null === $activityReader ? null : new ReferenceConfigurator($activity['identity_resolver']), (new ReferenceConfigurator('logger'))->nullOnInvalid()]);
        $handler = $password['change_handler'];
        if (null !== $handler) {
            if (!is_string($handler) || '' === $handler || !is_string($password['rate_limiter']) || '' === $password['rate_limiter']
                || !is_string($password['login_route']) || '' === $password['login_route']) {
                throw new \InvalidArgumentException('Password change requires a host handler, a rate limiter and a trusted login route.');
            }
            $services->set(PasswordChangeController::class)
                ->args([new ReferenceConfigurator('novora_user_center.configuration'), new ReferenceConfigurator('security.authorization_checker'), new ReferenceConfigurator('security.token_storage'), new ReferenceConfigurator('form.factory'), new ReferenceConfigurator(PasswordPolicy::class), new ReferenceConfigurator($handler), new ReferenceConfigurator($password['rate_limiter']), new ReferenceConfigurator(PasswordActivityRecorder::class), new ReferenceConfigurator('twig'), new ReferenceConfigurator('router'), $password['login_route'], new ReferenceConfigurator('security.csrf.token_manager'), new ReferenceConfigurator('security.firewall.map'), new ReferenceConfigurator('translator')])
                ->tag('controller.service_arguments');
        }
    }

    /** @param array<string, mixed> $risk */
    private function registerRisk(ServicesConfigurator $services, array $risk): ?ReferenceConfigurator
    {
        $riskListener = null;
        if (null !== $risk['identity_resolver']) {
            foreach (['identity_resolver', 'connection', 'source', 'secret'] as $key) {
                if (!is_string($risk[$key]) || '' === trim($risk[$key])) {
                    throw new \InvalidArgumentException('Risk monitoring requires a non-empty '.$key.' setting.');
                }
            }
            $riskSettings = new RiskConfiguration($risk['source'], $risk['firewalls'], $risk['retention_days']);
            $services->set(RiskConfiguration::class)->args([$riskSettings->source, $riskSettings->firewalls, $riskSettings->retentionDays]);
            $services->set(RiskKeys::class)->args([new ReferenceConfigurator(RiskConfiguration::class), $risk['secret']]);
            $services->set(RiskSchema::class)->args([new ReferenceConfigurator($risk['connection'])]);
            $services->set(RiskStore::class)->args([new ReferenceConfigurator($risk['connection']), new ReferenceConfigurator(RiskConfiguration::class)]);
            $services->set(RiskMaintenanceCommand::class)
                ->args([new ReferenceConfigurator(RiskSchema::class), new ReferenceConfigurator(RiskStore::class)])->tag('console.command');
            $detectors = [];
            $rules = $risk['rules'];
            foreach ([
                'brute_force' => [RiskEventType::LoginFailed, RiskScope::Target, false],
                'failed_client' => [RiskEventType::LoginFailed, RiskScope::Client, false],
                'password_spraying' => [RiskEventType::LoginFailed, RiskScope::Client, true],
                'recovery_requests' => [RiskEventType::RecoveryRequested, RiskScope::Client, false],
                'recovery_target' => [RiskEventType::RecoveryRequested, RiskScope::Target, false],
            ] as $code => [$type, $scope, $distinct]) {
                $rule = $rules[$code];
                if ($rule['enabled']) {
                    $id = 'novora_user_center.risk.detector.'.$code;
                    $services->set($id, ThresholdDetector::class)->args([$code, $type, $scope, $rule['threshold'], $rule['window'], $rule['score'], $distinct]);
                    $detectors[] = new ReferenceConfigurator($id);
                }
            }
            $geo = $risk['geolocation_provider'];
            if (null !== $geo && (!is_string($geo) || '' === trim($geo))) {
                throw new \InvalidArgumentException('Invalid risk geolocation provider.');
            }
            foreach (['unfamiliar_client' => RiskContext::ClientProfile, 'new_country' => RiskContext::Country] as $code => $context) {
                if ($rules[$code]['enabled'] && (RiskContext::Country !== $context || null !== $geo)) {
                    $id = 'novora_user_center.risk.detector.'.$code;
                    $services->set($id, NewContextDetector::class)->args([new ReferenceConfigurator(RiskConfiguration::class), $context, $rules[$code]['score']]);
                    $detectors[] = new ReferenceConfigurator($id);
                }
            }
            $travel = $rules['impossible_travel'];
            if ($travel['enabled']) {
                if (null === $geo) {
                    throw new \InvalidArgumentException('Impossible travel requires an explicit geolocation provider.');
                }
                $services->set(ImpossibleTravelDetector::class)
                    ->args([$travel['minimum_distance_km'], $travel['maximum_speed_kmh'], $travel['window'], $travel['score']]);
                $detectors[] = new ReferenceConfigurator(ImpossibleTravelDetector::class);
            }
            if (!array_is_list($risk['custom_detectors']) || count(array_unique($risk['custom_detectors'])) !== count($risk['custom_detectors'])) {
                throw new \InvalidArgumentException('Custom risk detectors must be a distinct service list.');
            }
            foreach ($risk['custom_detectors'] as $detector) {
                if (!is_string($detector) || '' === trim($detector)) {
                    throw new \InvalidArgumentException('Invalid custom risk detector service.');
                }
                $detectors[] = new ReferenceConfigurator($detector);
            }
            $services->set(RiskMonitor::class)->args([new ReferenceConfigurator(RiskStore::class), $detectors, (new ReferenceConfigurator('logger'))->nullOnInvalid()]);
            $listener = $services->set(RiskListener::class)
                ->args([new ReferenceConfigurator(RiskConfiguration::class), new ReferenceConfigurator(RiskKeys::class), new ReferenceConfigurator(RiskMonitor::class), new ReferenceConfigurator($risk['identity_resolver']), new ReferenceConfigurator('security.token_storage'), new ReferenceConfigurator('security.authentication.trust_resolver'), new ReferenceConfigurator('security.firewall.map'), null === $geo ? null : new ReferenceConfigurator($geo), $travel['enabled'], (new ReferenceConfigurator('logger'))->nullOnInvalid()]);
            foreach ($riskSettings->firewalls as $firewall) {
                $dispatcher = 'security.event_dispatcher.'.$firewall;
                $listener
                    ->tag('kernel.event_listener', ['event' => LoginSuccessEvent::class, 'method' => 'loginSucceeded', 'priority' => -128, 'dispatcher' => $dispatcher])
                    ->tag('kernel.event_listener', ['event' => LoginFailureEvent::class, 'method' => 'loginFailed', 'dispatcher' => $dispatcher]);
            }
            $riskListener = new ReferenceConfigurator(RiskListener::class);
        }

        return $riskListener;
    }

    /** @param array<string, mixed> $recovery */
    private function registerRecovery(ServicesConfigurator $services, array $recovery, ?ReferenceConfigurator $riskListener): void
    {
        if (null !== $recovery['handler']) {
            if (!interface_exists(ResetPasswordHelperInterface::class) || !interface_exists(TransportInterface::class)
                || !interface_exists(SenderInterface::class) || !extension_loaded('sodium')) {
                throw new \LogicException('Recovery requires symfonycasts/reset-password-bundle, symfony/mailer, symfony/messenger and ext-sodium.');
            }
            foreach (['handler', 'public_origin', 'sender', 'login_route', 'locale', 'request_transport', 'request_limiter', 'completion_limiter', 'delivery_transport', 'token_repository', 'outbox_connection', 'outbox_source', 'outbox_key'] as $key) {
                if (!is_string($recovery[$key]) || '' === trim($recovery[$key])) {
                    throw new \InvalidArgumentException('Recovery requires a non-empty '.$key.' setting.');
                }
            }
            if ($recovery['token_throttle'] > $recovery['token_lifetime']) {
                throw new \InvalidArgumentException('Recovery token throttle cannot exceed token lifetime.');
            }
            // Let Symfony resolve environment placeholders before constructor validation.
            $services->set(RecoverySettings::class)
                ->args([$recovery['public_origin'], $recovery['sender'], $recovery['login_route'], $recovery['locale']]);
            $services->set(RecoveryDeliveryCipher::class)->args([$recovery['outbox_key'], $recovery['outbox_source']]);
            $services->set(RecoveryOutboxSchema::class)->args([new ReferenceConfigurator($recovery['outbox_connection'])]);
            $services->set(RecoveryOutboxStore::class)
                ->args([new ReferenceConfigurator($recovery['outbox_connection']), new ReferenceConfigurator(RecoveryDeliveryCipher::class), $recovery['outbox_source']]);
            $services->set(SymfonyCastsRecoveryTokenStore::class)
                ->args([new ReferenceConfigurator($recovery['token_repository']), '%kernel.secret%', $recovery['token_lifetime'], $recovery['token_throttle']]);
            $services->set(RecoveryPersistence::class)
                ->args([new ReferenceConfigurator($recovery['handler']), new ReferenceConfigurator(SymfonyCastsRecoveryTokenStore::class), new ReferenceConfigurator(PasswordPolicy::class), new ReferenceConfigurator('validator'), new ReferenceConfigurator(RecoveryOutboxStore::class)]);
            $services->set(RecoveryService::class)
                ->args([new ReferenceConfigurator(RecoveryPersistence::class), new ReferenceConfigurator(PasswordActivityRecorder::class)]);
            $services->set(RecoveryMailer::class)
                ->args([new ReferenceConfigurator(RecoverySettings::class), new ReferenceConfigurator($recovery['delivery_transport']), new ReferenceConfigurator('router'), new ReferenceConfigurator('twig'), new ReferenceConfigurator('translator')]);
            $services->set(RecoveryDeliveryWorker::class)
                ->args([new ReferenceConfigurator(RecoveryOutboxStore::class), new ReferenceConfigurator(RecoveryDeliveryCipher::class), new ReferenceConfigurator(RecoveryService::class), new ReferenceConfigurator(RecoveryMailer::class), (new ReferenceConfigurator('logger'))->nullOnInvalid()]);
            $services->set(RecoveryOutboxCommand::class)
                ->args([new ReferenceConfigurator(RecoveryOutboxSchema::class), new ReferenceConfigurator(RecoveryOutboxStore::class), new ReferenceConfigurator(RecoveryDeliveryWorker::class)])
                ->tag('console.command');
            $services->set(RecoveryRequestHandler::class)
                ->args([new ReferenceConfigurator(RecoveryService::class), (new ReferenceConfigurator('logger'))->nullOnInvalid()])
                ->tag('messenger.message_handler');
            $services->set(RecoveryController::class)
                ->args([new ReferenceConfigurator('novora_user_center.configuration'), new ReferenceConfigurator(RecoverySettings::class), new ReferenceConfigurator(RecoveryService::class), new ReferenceConfigurator(PasswordPolicy::class), new ReferenceConfigurator('form.factory'), new ReferenceConfigurator('security.csrf.token_manager'), new ReferenceConfigurator('security.firewall.map'), new ReferenceConfigurator('security.token_storage'), new ReferenceConfigurator($recovery['request_transport']), new ReferenceConfigurator($recovery['request_limiter']), new ReferenceConfigurator($recovery['completion_limiter']), new ReferenceConfigurator('router'), new ReferenceConfigurator('twig'), (new ReferenceConfigurator('logger'))->nullOnInvalid(), $riskListener])
                ->tag('controller.service_arguments');
        }
    }

    /**
     * @param array<string, mixed> $avatar
     * @param array<string, mixed> $columns
     */
    private function registerAvatar(ServicesConfigurator $services, array $avatar, array $columns): ?ReferenceConfigurator
    {
        $avatarPresenter = null;
        $avatarStore = null;
        $nameColumn = $avatar['name_column'];
        $emailColumn = $avatar['gravatar_email_column'];
        $provider = $avatar['provider'];
        if (null !== $nameColumn && (!is_string($nameColumn) || 'text' !== ($columns[$nameColumn]['type'] ?? null))) {
            throw new \InvalidArgumentException('Avatar name_column must reference an explicitly configured text column.');
        }
        if (null !== $emailColumn && (null === $nameColumn || !is_string($emailColumn) || 'text' !== ($columns[$emailColumn]['type'] ?? null))) {
            throw new \InvalidArgumentException('Gravatar requires explicit text name and email columns.');
        }
        if (null !== $provider && (null === $nameColumn || !is_string($provider) || '' === $provider)) {
            throw new \InvalidArgumentException('A custom avatar provider requires a name column and a service ID.');
        }
        if (null !== $avatar['storage_directory']) {
            if (null === $nameColumn || !is_string($avatar['storage_directory']) || '' === $avatar['storage_directory']
                || !is_string($avatar['source']) || !preg_match('/\A[a-z0-9][a-z0-9_.-]{0,63}\z/', $avatar['source'])
                || !is_string($avatar['identity_resolver']) || '' === $avatar['identity_resolver']
                || !is_string($avatar['rate_limiter']) || '' === $avatar['rate_limiter'] || !extension_loaded('gd')) {
                throw new \InvalidArgumentException('Local avatars require ext-gd, a name column, a private directory, source, identity resolver and rate limiter.');
            }
            $services->set(AvatarImageProcessor::class);
            $services->set(LocalAvatarStore::class)
                ->args([$avatar['storage_directory'], $avatar['source'], new ReferenceConfigurator(AvatarImageProcessor::class)]);
            $avatarStore = new ReferenceConfigurator(LocalAvatarStore::class);
            $services->set(AvatarAccountController::class)
                ->args([new ReferenceConfigurator('novora_user_center.configuration'), new ReferenceConfigurator('security.authorization_checker'), new ReferenceConfigurator('security.token_storage'), new ReferenceConfigurator($avatar['identity_resolver']), $avatarStore, new ReferenceConfigurator('security.csrf.token_manager'), new ReferenceConfigurator('security.firewall.map'), new ReferenceConfigurator($avatar['rate_limiter']), new ReferenceConfigurator('router'), new ReferenceConfigurator('twig')])
                ->tag('controller.service_arguments');
        }
        if (null !== $nameColumn) {
            if (null !== $emailColumn) {
                $services->set(GravatarProvider::class)->args([$emailColumn]);
            }
            $services->set(AvatarPresenter::class)
                ->args([$nameColumn, new ReferenceConfigurator('router'), $avatarStore, null === $provider ? null : new ReferenceConfigurator($provider), null === $emailColumn ? null : new ReferenceConfigurator(GravatarProvider::class), (new ReferenceConfigurator('logger'))->nullOnInvalid()]);
            $avatarPresenter = new ReferenceConfigurator(AvatarPresenter::class);
        }
        $services->set(AvatarImageController::class)
            ->args([new ReferenceConfigurator(AccountActions::class), new ReferenceConfigurator(UserDirectoryInterface::class), $avatarStore])
            ->tag('controller.service_arguments');

        return $avatarPresenter;
    }

    /**
     * @param array<string, mixed> $lifecycle
     * @param array<string, mixed> $activity
     */
    private function registerLifecycle(ServicesConfigurator $services, array $lifecycle, array $activity, ?ReferenceConfigurator $activityReader): void
    {
        $operations = $lifecycle['operations'];
        $lifecycleHandler = $lifecycle['handler'];
        $lifecycleForm = $lifecycle['form'];
        if (!array_is_list($operations) || array_diff($operations, array_column(LifecycleOperation::cases(), 'value'))
            || count(array_unique($operations)) !== count($operations)
            || (null !== $lifecycleHandler && (!is_string($lifecycleHandler) || '' === trim($lifecycleHandler)))
            || (null !== $lifecycleForm && (!is_string($lifecycleForm) || '' === trim($lifecycleForm)))
            || ([] !== $operations && (null === $lifecycleHandler || null === $lifecycleForm))) {
            throw new \InvalidArgumentException('Lifecycle operations require a host command handler, form adapter and an explicit, distinct operation list.');
        }
        $lifecycleRef = null === $lifecycleHandler || [] === $operations ? null : new ReferenceConfigurator($lifecycleHandler);
        $formRef = null === $lifecycleForm || [] === $operations ? null : new ReferenceConfigurator($lifecycleForm);
        $services->set(LifecycleActions::class)->args([new ReferenceConfigurator('security.authorization_checker'), $operations]);
        $services->set(LifecycleVoter::class)
            ->args([new ReferenceConfigurator('novora_user_center.configuration'), new ReferenceConfigurator('security.access.decision_manager'), $lifecycleRef, $operations])
            ->tag('security.voter');
        $services->set(LifecycleActivityRecorder::class)
            ->args([null === $activityReader ? null : new ReferenceConfigurator(ActivityStore::class), null === $activityReader ? null : new ReferenceConfigurator($activity['identity_resolver']), (new ReferenceConfigurator('logger'))->nullOnInvalid()]);
        $services->set(LifecycleController::class)
            ->args([new ReferenceConfigurator(UserDirectoryInterface::class), new ReferenceConfigurator('novora_user_center.configuration'), new ReferenceConfigurator(AccountActions::class), new ReferenceConfigurator(LifecycleActions::class), new ReferenceConfigurator(LifecycleActivityRecorder::class), new ReferenceConfigurator('twig'), new ReferenceConfigurator('security.firewall.map'), $lifecycleRef, $formRef, null === $lifecycleRef ? null : new ReferenceConfigurator('security.csrf.token_manager')])
            ->tag('controller.service_arguments');
    }

    /** @param array<string, mixed> $securityCenter */
    private function registerSecurityCenter(ServicesConfigurator $services, array $securityCenter, ?ReferenceConfigurator $sessionAdmin, ?ReferenceConfigurator $activityReader, ?ReferenceConfigurator $riskListener): ?ReferenceConfigurator
    {
        $centerAccess = null;
        if ($securityCenter['enabled']) {
            $services->set(SecurityCenterAccess::class)
                ->args([new ReferenceConfigurator(DirectoryAccess::class), new ReferenceConfigurator('security.authorization_checker'), $sessionAdmin]);
            $centerAccess = new ReferenceConfigurator(SecurityCenterAccess::class);
            $services->set(SecurityCenterReader::class)
                ->args([new ReferenceConfigurator('novora_user_center.configuration'), new ReferenceConfigurator(UserDirectoryInterface::class), $centerAccess, null === $activityReader ? null : new ReferenceConfigurator(ActivityStore::class), null === $riskListener ? null : new ReferenceConfigurator(RiskStore::class), null === $sessionAdmin ? null : new ReferenceConfigurator(SessionStore::class), $securityCenter['list_limit'], (new ReferenceConfigurator('logger'))->nullOnInvalid()]);
            $services->set(SecurityCenterController::class)
                ->args([new ReferenceConfigurator('novora_user_center.configuration'), $centerAccess, new ReferenceConfigurator(SecurityCenterReader::class), new ReferenceConfigurator(UserDirectoryInterface::class), $securityCenter['list_limit'], new ReferenceConfigurator('twig')])
                ->tag('controller.service_arguments');
        }

        return $centerAccess;
    }

    private function supportsNativeImpersonation(): bool
    {
        foreach (['symfony/http-kernel', 'symfony/security-bundle', 'symfony/security-http'] as $package) {
            if (version_compare(InstalledVersions::getVersion($package) ?? '0', '8.2.0', '<')) {
                return false;
            }
        }

        return true;
    }
}
