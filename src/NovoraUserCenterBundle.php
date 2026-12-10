<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle;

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
use Novora\UserCenterBundle\Command\RiskMaintenanceCommand;
use Novora\UserCenterBundle\Command\SessionMaintenanceCommand;
use Novora\UserCenterBundle\Controller\AvatarImageController;
use Novora\UserCenterBundle\Controller\DirectoryController;
use Novora\UserCenterBundle\Controller\EditController;
use Novora\UserCenterBundle\Controller\LifecycleController;
use Novora\UserCenterBundle\Controller\SwitchController;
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
use Novora\UserCenterBundle\Recovery\RecoveryMailer;
use Novora\UserCenterBundle\Recovery\RecoveryRequestHandler;
use Novora\UserCenterBundle\Recovery\RecoveryService;
use Novora\UserCenterBundle\Recovery\RecoverySettings;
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
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\SecurityEvents;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class NovoraUserCenterBundle extends AbstractBundle
{
    protected string $extensionAlias = 'novora_user_center';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('user_class')->defaultNull()->end()
                ->scalarNode('adapter')->defaultNull()->end()
                ->scalarNode('access_role')->defaultValue('ROLE_USER_CENTER_ADMIN')->cannotBeEmpty()->end()
                ->integerNode('page_size')->min(1)->max(100)->defaultValue(25)->end()
                ->scalarNode('status_column')->defaultNull()->end()
                ->arrayNode('columns')->useAttributeAsKey('name')->requiresAtLeastOneElement()->isRequired()
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('field')->defaultNull()->end()
                            ->scalarNode('label')->isRequired()->cannotBeEmpty()->end()
                            ->enumNode('type')->values(['text', 'boolean', 'datetime', 'list'])->defaultValue('text')->end()
                            ->booleanNode('searchable')->defaultFalse()->end()
                            ->booleanNode('sortable')->defaultFalse()->end()
                            ->scalarNode('template')->defaultNull()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('activity')->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('identity_resolver')->defaultNull()->end()
                        ->scalarNode('source')->defaultNull()->end()
                        ->scalarNode('connection')->defaultNull()->end()
                        ->arrayNode('firewalls')->scalarPrototype()->end()->defaultValue([])->end()
                        ->integerNode('online_window')->min(11)->max(3600)->defaultValue(300)->end()
                        ->integerNode('write_interval')->min(10)->max(3599)->defaultValue(60)->end()
                        ->integerNode('retention_days')->min(1)->max(365)->defaultValue(30)->end()
                        ->integerNode('history_limit')->min(1)->max(100)->defaultValue(25)->end()
                    ->end()
                ->end()
                ->arrayNode('password')->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('min_length')->min(8)->max(1024)->defaultValue(15)->end()
                        ->integerNode('max_length')->min(64)->max(1024)->defaultValue(128)->end()
                        ->integerNode('min_strength')->min(1)->max(4)->defaultValue(3)->end()
                        ->booleanNode('check_compromised')->defaultFalse()->end()
                        ->scalarNode('additional_constraints')->defaultNull()->end()
                        ->scalarNode('change_handler')->defaultNull()->end()
                        ->scalarNode('rate_limiter')->defaultNull()->end()
                        ->scalarNode('login_route')->defaultNull()->end()
                    ->end()
                ->end()
                ->arrayNode('sessions')->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('identity_resolver')->defaultNull()->end()
                        ->scalarNode('connection')->defaultNull()->end()
                        ->scalarNode('source')->defaultNull()->end()
                        ->scalarNode('firewall')->defaultNull()->end()
                        ->scalarNode('login_route')->defaultNull()->end()
                        ->scalarNode('admin_policy')->defaultNull()->end()
                        ->integerNode('idle_timeout')->min(60)->max(2592000)->defaultValue(3600)->end()
                        ->integerNode('maximum_lifetime')->min(60)->max(2592000)->defaultValue(604800)->end()
                        ->integerNode('write_interval')->min(10)->max(3600)->defaultValue(60)->end()
                        ->integerNode('list_limit')->min(1)->max(100)->defaultValue(50)->end()
                    ->end()
                ->end()
                ->arrayNode('security_center')->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->integerNode('list_limit')->min(1)->max(100)->defaultValue(50)->end()
                    ->end()
                ->end()
                ->arrayNode('risk')->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('identity_resolver')->defaultNull()->end()
                        ->scalarNode('connection')->defaultNull()->end()
                        ->scalarNode('source')->defaultNull()->end()
                        ->scalarNode('secret')->defaultNull()->end()
                        ->arrayNode('firewalls')->scalarPrototype()->end()->defaultValue([])->end()
                        ->integerNode('retention_days')->min(1)->max(365)->defaultValue(30)->end()
                        ->scalarNode('geolocation_provider')->defaultNull()->end()
                        ->arrayNode('custom_detectors')->scalarPrototype()->end()->defaultValue([])->end()
                        ->arrayNode('rules')->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('brute_force')->addDefaultsIfNotSet()
                                    ->children()
                                        ->booleanNode('enabled')->defaultTrue()->end()
                                        ->integerNode('threshold')->min(2)->max(10000)->defaultValue(5)->end()
                                        ->integerNode('window')->min(60)->max(86400)->defaultValue(300)->end()
                                        ->integerNode('score')->min(1)->max(100)->defaultValue(65)->end()
                                    ->end()
                                ->end()
                                ->arrayNode('failed_client')->addDefaultsIfNotSet()
                                    ->children()
                                        ->booleanNode('enabled')->defaultTrue()->end()
                                        ->integerNode('threshold')->min(2)->max(10000)->defaultValue(20)->end()
                                        ->integerNode('window')->min(60)->max(86400)->defaultValue(300)->end()
                                        ->integerNode('score')->min(1)->max(100)->defaultValue(60)->end()
                                    ->end()
                                ->end()
                                ->arrayNode('password_spraying')->addDefaultsIfNotSet()
                                    ->children()
                                        ->booleanNode('enabled')->defaultTrue()->end()
                                        ->integerNode('threshold')->min(2)->max(10000)->defaultValue(10)->end()
                                        ->integerNode('window')->min(60)->max(86400)->defaultValue(600)->end()
                                        ->integerNode('score')->min(1)->max(100)->defaultValue(75)->end()
                                    ->end()
                                ->end()
                                ->arrayNode('recovery_requests')->addDefaultsIfNotSet()
                                    ->children()
                                        ->booleanNode('enabled')->defaultTrue()->end()
                                        ->integerNode('threshold')->min(2)->max(10000)->defaultValue(5)->end()
                                        ->integerNode('window')->min(60)->max(86400)->defaultValue(1800)->end()
                                        ->integerNode('score')->min(1)->max(100)->defaultValue(55)->end()
                                    ->end()
                                ->end()
                                ->arrayNode('recovery_target')->addDefaultsIfNotSet()
                                    ->children()
                                        ->booleanNode('enabled')->defaultTrue()->end()
                                        ->integerNode('threshold')->min(2)->max(10000)->defaultValue(5)->end()
                                        ->integerNode('window')->min(60)->max(86400)->defaultValue(1800)->end()
                                        ->integerNode('score')->min(1)->max(100)->defaultValue(55)->end()
                                    ->end()
                                ->end()
                                ->arrayNode('unfamiliar_client')->addDefaultsIfNotSet()
                                    ->children()
                                        ->booleanNode('enabled')->defaultTrue()->end()
                                        ->integerNode('score')->min(1)->max(100)->defaultValue(35)->end()
                                    ->end()
                                ->end()
                                ->arrayNode('new_country')->addDefaultsIfNotSet()
                                    ->children()
                                        ->booleanNode('enabled')->defaultTrue()->end()
                                        ->integerNode('score')->min(1)->max(100)->defaultValue(50)->end()
                                    ->end()
                                ->end()
                                ->arrayNode('impossible_travel')->addDefaultsIfNotSet()
                                    ->children()
                                        ->booleanNode('enabled')->defaultFalse()->end()
                                        ->integerNode('minimum_distance_km')->min(100)->max(20000)->defaultValue(500)->end()
                                        ->integerNode('maximum_speed_kmh')->min(100)->max(10000)->defaultValue(900)->end()
                                        ->integerNode('window')->min(60)->max(86400)->defaultValue(86400)->end()
                                        ->integerNode('score')->min(1)->max(100)->defaultValue(80)->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('recovery')->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('handler')->defaultNull()->end()
                        ->scalarNode('public_origin')->defaultNull()->end()
                        ->scalarNode('sender')->defaultNull()->end()
                        ->scalarNode('login_route')->defaultNull()->end()
                        ->scalarNode('locale')->defaultValue('en')->end()
                        ->scalarNode('request_transport')->defaultNull()->end()
                        ->scalarNode('request_limiter')->defaultNull()->end()
                        ->scalarNode('completion_limiter')->defaultNull()->end()
                        ->scalarNode('mailer')->defaultValue('mailer')->end()
                    ->end()
                ->end()
                ->arrayNode('avatar')->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('name_column')->defaultNull()->end()
                        ->scalarNode('provider')->defaultNull()->end()
                        ->scalarNode('gravatar_email_column')->defaultNull()->end()
                        ->scalarNode('storage_directory')->defaultNull()->end()
                        ->scalarNode('source')->defaultNull()->end()
                        ->scalarNode('identity_resolver')->defaultNull()->end()
                        ->scalarNode('rate_limiter')->defaultNull()->end()
                    ->end()
                ->end()
                ->arrayNode('lifecycle')->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('handler')->defaultNull()->end()
                        ->arrayNode('operations')->scalarPrototype()->end()->defaultValue([])->end()
                    ->end()
                ->end()
                ->arrayNode('editing')->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('handler')->defaultNull()->end()
                    ->end()
                ->end()
                ->arrayNode('impersonation')->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('adapter')->defaultNull()->end()
                        ->scalarNode('landing_route')->defaultNull()->end()
                    ->end()
                ->end()
                ->arrayNode('design')->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('layout')->defaultValue('@NovoraUserCenter/layout.html.twig')->end()
                        ->enumNode('theme')->values(['auto', 'light', 'dark'])->defaultValue('auto')->end()
                        ->scalarNode('title')->defaultValue('directory.title')->end()
                    ->end()
                ->end()
            ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        if (null === $config['adapter'] && (null === $config['user_class'] || '' === $config['user_class'])) {
            throw new \InvalidArgumentException('Configure novora_user_center.user_class or a custom adapter.');
        }
        // Validate configuration before any request can reach the directory.
        new DirectoryConfiguration($config['access_role'], $config['columns'], $config['page_size'], $config['status_column'], $config['design']['layout'], $config['design']['theme'], $config['design']['title']);
        $services = $configurator->services();
        $services->set('novora_user_center.configuration', DirectoryConfiguration::class)
            ->args([$config['access_role'], $config['columns'], $config['page_size'], $config['status_column'], $config['design']['layout'], $config['design']['theme'], $config['design']['title']]);
        if (null === $config['adapter']) {
            $services->set('novora_user_center.directory.doctrine', DoctrineUserDirectory::class)
                ->args([service('doctrine'), $config['user_class'], service('novora_user_center.configuration')]);
            $services->alias(UserDirectoryInterface::class, 'novora_user_center.directory.doctrine');
        } else {
            $services->alias(UserDirectoryInterface::class, $config['adapter']);
        }
        $editor = $config['editing']['handler'];
        $switchAdapter = $config['impersonation']['adapter'];
        $landingRoute = $config['impersonation']['landing_route'];
        if (null !== $switchAdapter && (!$this->supportsNativeImpersonation() || !is_string($landingRoute) || '' === $landingRoute)) {
            throw new \InvalidArgumentException('Novora impersonation requires Symfony 8.2+ and a landing route.');
        }
        $editorRef = null === $editor ? null : service($editor);
        $switchRef = null === $switchAdapter ? null : service($switchAdapter);
        $services->set(AccountActions::class)
            ->args([service('novora_user_center.configuration'), service('security.authorization_checker'), service('security.token_storage'), $editorRef, $switchRef]);
        $services->set(AccountActionVoter::class)
            ->args([service('novora_user_center.configuration'), service('security.access.decision_manager'), $editorRef, $switchRef])
            ->tag('security.voter');
        $services->set(EditController::class)
            ->args([service(UserDirectoryInterface::class), service('novora_user_center.configuration'), service(AccountActions::class), service('twig'), $editorRef, null === $editor ? null : service('security.csrf.token_manager')])
            ->tag('controller.service_arguments');
        $services->set(SwitchController::class)->tag('controller.service_arguments');
        if (null !== $switchAdapter) {
            $services->set(SwitchRequestGuard::class)
                ->args([service('security.firewall.map'), service('router'), $landingRoute])
                ->autoconfigure();
        }
        $activity = $config['activity'];
        $activityReader = null;
        if (null !== $activity['identity_resolver']) {
            if (!is_string($activity['source']) || !is_string($activity['identity_resolver']) || '' === $activity['identity_resolver']
                || !is_string($activity['connection']) || '' === $activity['connection']) {
                throw new \InvalidArgumentException('Activity requires a source, an identity resolver and an explicit DBAL connection service.');
            }
            $settings = new ActivityConfiguration($activity['source'], $activity['firewalls'], $activity['online_window'], $activity['write_interval'], $activity['retention_days'], $activity['history_limit']);
            $services->set(ActivityConfiguration::class)
                ->args([$settings->source, $settings->firewalls, $settings->onlineWindow, $settings->writeInterval, $settings->retentionDays, $settings->historyLimit]);
            $services->set(ActivitySchema::class)->args([service($activity['connection'])]);
            $services->set(ActivityStore::class)->args([service($activity['connection']), service(ActivityConfiguration::class)]);
            $services->set(ActivityReader::class)->args([service(ActivityStore::class), service(ActivityConfiguration::class), service('logger')->nullOnInvalid()]);
            $services->set(ActivityMaintenanceCommand::class)
                ->args([service(ActivitySchema::class), service(ActivityStore::class)])
                ->tag('console.command');
            $listener = $services->set(ActivityListener::class)
                ->args([service(ActivityStore::class), service(ActivityConfiguration::class), service($activity['identity_resolver']), service('security.token_storage'), service('security.authentication.trust_resolver'), service('security.firewall.map'), service('logger')->nullOnInvalid()])
                ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'response', 'priority' => 8])
                ->tag('kernel.event_listener', ['event' => SecurityEvents::SWITCH_USER, 'method' => 'switched']);
            foreach ($settings->firewalls as $firewall) {
                $dispatcher = 'security.event_dispatcher.'.$firewall;
                $listener
                    ->tag('kernel.event_listener', ['event' => LoginSuccessEvent::class, 'method' => 'loginSucceeded', 'dispatcher' => $dispatcher])
                    ->tag('kernel.event_listener', ['event' => LoginFailureEvent::class, 'method' => 'loginFailed', 'dispatcher' => $dispatcher])
                    ->tag('kernel.event_listener', ['event' => LogoutEvent::class, 'method' => 'logout', 'dispatcher' => $dispatcher]);
            }
            $activityReader = service(ActivityReader::class);
        }
        $sessions = $config['sessions'];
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
            $services->set(SessionSchema::class)->args([service($sessions['connection'])]);
            $services->set(SessionStore::class)->args([service($sessions['connection']), service(SessionConfiguration::class)]);
            $services->set(SessionMaintenanceCommand::class)
                ->args([service(SessionSchema::class), service(SessionStore::class)])->tag('console.command');
            $services->set(SessionGuard::class)
                ->args([service(SessionConfiguration::class), service(SessionStore::class), service($sessions['identity_resolver']), service('security.firewall.map'), service('security.token_storage'), service('security.authentication.trust_resolver'), service('router'), $sessions['login_route'], service('logger')->nullOnInvalid()])
                ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'beforeFirewall', 'priority' => 10])
                ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'afterFirewall', 'priority' => 0])
                ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'response', 'priority' => 9])
                ->tag('kernel.event_listener', ['event' => LoginSuccessEvent::class, 'method' => 'loginSucceeded', 'priority' => -64, 'dispatcher' => 'security.event_dispatcher.'.$sessionSettings->firewall])
                ->tag('kernel.event_listener', ['event' => LogoutEvent::class, 'method' => 'logout', 'priority' => 64, 'dispatcher' => 'security.event_dispatcher.'.$sessionSettings->firewall])
                ->tag('kernel.event_listener', ['event' => SecurityEvents::SWITCH_USER, 'method' => 'switched', 'priority' => 64]);
            $services->set(SessionAdminAccess::class)
                ->args([service(AccountActions::class), service('security.authorization_checker'), null === $policy ? null : service($policy)]);
            $sessionAdmin = service(SessionAdminAccess::class);
            $services->set(SessionRevocationRecorder::class)
                ->args([null === $activityReader ? null : service(ActivityStore::class), service('logger')->nullOnInvalid()]);
            $services->set(SessionController::class)
                ->args([service('novora_user_center.configuration'), service(SessionConfiguration::class), service(SessionGuard::class), service(SessionStore::class), service($sessions['identity_resolver']), $sessionAdmin, service(SessionRevocationRecorder::class), service(UserDirectoryInterface::class), service(AccountActions::class), service('security.authorization_checker'), service('security.csrf.token_manager'), service('router'), service('twig')])
                ->tag('controller.service_arguments');
        }
        $password = $config['password'];
        if ($password['min_length'] > $password['max_length']) {
            throw new \InvalidArgumentException('Password minimum length cannot exceed maximum length.');
        }
        $additional = $password['additional_constraints'];
        $services->set(PasswordPolicy::class)
            ->args([$password['min_length'], $password['max_length'], $password['min_strength'], $password['check_compromised'], null === $additional ? null : service($additional)]);
        $services->set(PasswordActivityRecorder::class)
            ->args([null === $activityReader ? null : service(ActivityStore::class), null === $activityReader ? null : service($activity['identity_resolver']), service('logger')->nullOnInvalid()]);
        $handler = $password['change_handler'];
        if (null !== $handler) {
            if (!is_string($handler) || '' === $handler || !is_string($password['rate_limiter']) || '' === $password['rate_limiter']
                || !is_string($password['login_route']) || '' === $password['login_route']) {
                throw new \InvalidArgumentException('Password change requires a host handler, a rate limiter and a trusted login route.');
            }
            $services->set(PasswordChangeController::class)
                ->args([service('novora_user_center.configuration'), service('security.authorization_checker'), service('security.token_storage'), service('form.factory'), service(PasswordPolicy::class), service($handler), service($password['rate_limiter']), service(PasswordActivityRecorder::class), service('twig'), service('router'), $password['login_route'], service('security.csrf.token_manager'), service('security.firewall.map'), service('translator')])
                ->tag('controller.service_arguments');
        }
        $risk = $config['risk'];
        $riskListener = null;
        if (null !== $risk['identity_resolver']) {
            foreach (['identity_resolver', 'connection', 'source', 'secret'] as $key) {
                if (!is_string($risk[$key]) || '' === trim($risk[$key])) {
                    throw new \InvalidArgumentException('Risk monitoring requires a non-empty '.$key.' setting.');
                }
            }
            $riskSettings = new RiskConfiguration($risk['source'], $risk['firewalls'], $risk['retention_days']);
            $services->set(RiskConfiguration::class)->args([$riskSettings->source, $riskSettings->firewalls, $riskSettings->retentionDays]);
            $services->set(RiskKeys::class)->args([service(RiskConfiguration::class), $risk['secret']]);
            $services->set(RiskSchema::class)->args([service($risk['connection'])]);
            $services->set(RiskStore::class)->args([service($risk['connection']), service(RiskConfiguration::class)]);
            $services->set(RiskMaintenanceCommand::class)
                ->args([service(RiskSchema::class), service(RiskStore::class)])->tag('console.command');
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
                    $detectors[] = service($id);
                }
            }
            $geo = $risk['geolocation_provider'];
            if (null !== $geo && (!is_string($geo) || '' === trim($geo))) {
                throw new \InvalidArgumentException('Invalid risk geolocation provider.');
            }
            foreach (['unfamiliar_client' => RiskContext::ClientProfile, 'new_country' => RiskContext::Country] as $code => $context) {
                if ($rules[$code]['enabled'] && (RiskContext::Country !== $context || null !== $geo)) {
                    $id = 'novora_user_center.risk.detector.'.$code;
                    $services->set($id, NewContextDetector::class)->args([service(RiskConfiguration::class), $context, $rules[$code]['score']]);
                    $detectors[] = service($id);
                }
            }
            $travel = $rules['impossible_travel'];
            if ($travel['enabled']) {
                if (null === $geo) {
                    throw new \InvalidArgumentException('Impossible travel requires an explicit geolocation provider.');
                }
                $services->set(ImpossibleTravelDetector::class)
                    ->args([$travel['minimum_distance_km'], $travel['maximum_speed_kmh'], $travel['window'], $travel['score']]);
                $detectors[] = service(ImpossibleTravelDetector::class);
            }
            if (!array_is_list($risk['custom_detectors']) || count(array_unique($risk['custom_detectors'])) !== count($risk['custom_detectors'])) {
                throw new \InvalidArgumentException('Custom risk detectors must be a distinct service list.');
            }
            foreach ($risk['custom_detectors'] as $detector) {
                if (!is_string($detector) || '' === trim($detector)) {
                    throw new \InvalidArgumentException('Invalid custom risk detector service.');
                }
                $detectors[] = service($detector);
            }
            $services->set(RiskMonitor::class)->args([service(RiskStore::class), $detectors, service('logger')->nullOnInvalid()]);
            $listener = $services->set(RiskListener::class)
                ->args([service(RiskConfiguration::class), service(RiskKeys::class), service(RiskMonitor::class), service($risk['identity_resolver']), service('security.token_storage'), service('security.authentication.trust_resolver'), service('security.firewall.map'), null === $geo ? null : service($geo), $travel['enabled'], service('logger')->nullOnInvalid()]);
            foreach ($riskSettings->firewalls as $firewall) {
                $dispatcher = 'security.event_dispatcher.'.$firewall;
                $listener
                    ->tag('kernel.event_listener', ['event' => LoginSuccessEvent::class, 'method' => 'loginSucceeded', 'priority' => -128, 'dispatcher' => $dispatcher])
                    ->tag('kernel.event_listener', ['event' => LoginFailureEvent::class, 'method' => 'loginFailed', 'dispatcher' => $dispatcher]);
            }
            $riskListener = service(RiskListener::class);
        }
        $recovery = $config['recovery'];
        if (null !== $recovery['handler']) {
            if (!interface_exists(ResetPasswordHelperInterface::class) || !interface_exists(MailerInterface::class)
                || !interface_exists(SenderInterface::class)) {
                throw new \LogicException('Recovery requires symfonycasts/reset-password-bundle, symfony/mailer and symfony/messenger.');
            }
            foreach (['handler', 'public_origin', 'sender', 'login_route', 'locale', 'request_transport', 'request_limiter', 'completion_limiter', 'mailer'] as $key) {
                if (!is_string($recovery[$key]) || '' === trim($recovery[$key])) {
                    throw new \InvalidArgumentException('Recovery requires a non-empty '.$key.' setting.');
                }
            }
            $settings = new RecoverySettings($recovery['public_origin'], $recovery['sender'], $recovery['login_route'], $recovery['locale']);
            $services->set(RecoverySettings::class)
                ->args([$settings->publicOrigin, $settings->sender, $settings->loginRoute, $settings->locale]);
            $services->set(RecoveryService::class)
                ->args([service($recovery['handler']), service(ResetPasswordHelperInterface::class), service(PasswordPolicy::class), service('validator'), service(PasswordActivityRecorder::class)]);
            $services->set(RecoveryMailer::class)
                ->args([service(RecoverySettings::class), service($recovery['mailer']), service('router'), service('twig'), service('translator')]);
            $services->set(RecoveryRequestHandler::class)
                ->args([service(RecoveryService::class), service(RecoveryMailer::class), service('logger')->nullOnInvalid()])
                ->tag('messenger.message_handler');
            $services->set(RecoveryController::class)
                ->args([service('novora_user_center.configuration'), service(RecoverySettings::class), service(RecoveryService::class), service(PasswordPolicy::class), service('form.factory'), service('security.csrf.token_manager'), service('security.firewall.map'), service('security.token_storage'), service($recovery['request_transport']), service($recovery['request_limiter']), service($recovery['completion_limiter']), service('router'), service('twig'), service('logger')->nullOnInvalid(), $riskListener])
                ->tag('controller.service_arguments');
        }
        $avatar = $config['avatar'];
        $avatarPresenter = null;
        $avatarStore = null;
        $nameColumn = $avatar['name_column'];
        $emailColumn = $avatar['gravatar_email_column'];
        $provider = $avatar['provider'];
        if (null !== $nameColumn && (!is_string($nameColumn) || 'text' !== ($config['columns'][$nameColumn]['type'] ?? null))) {
            throw new \InvalidArgumentException('Avatar name_column must reference an explicitly configured text column.');
        }
        if (null !== $emailColumn && (null === $nameColumn || !is_string($emailColumn) || 'text' !== ($config['columns'][$emailColumn]['type'] ?? null))) {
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
                ->args([$avatar['storage_directory'], $avatar['source'], service(AvatarImageProcessor::class)]);
            $avatarStore = service(LocalAvatarStore::class);
            $services->set(AvatarAccountController::class)
                ->args([service('novora_user_center.configuration'), service('security.authorization_checker'), service('security.token_storage'), service($avatar['identity_resolver']), $avatarStore, service('security.csrf.token_manager'), service('security.firewall.map'), service($avatar['rate_limiter']), service('router'), service('twig')])
                ->tag('controller.service_arguments');
        }
        if (null !== $nameColumn) {
            if (null !== $emailColumn) {
                $services->set(GravatarProvider::class)->args([$emailColumn]);
            }
            $services->set(AvatarPresenter::class)
                ->args([$nameColumn, service('router'), $avatarStore, null === $provider ? null : service($provider), null === $emailColumn ? null : service(GravatarProvider::class), service('logger')->nullOnInvalid()]);
            $avatarPresenter = service(AvatarPresenter::class);
        }
        $services->set(AvatarImageController::class)
            ->args([service(AccountActions::class), service(UserDirectoryInterface::class), $avatarStore])
            ->tag('controller.service_arguments');
        $lifecycle = $config['lifecycle'];
        $operations = $lifecycle['operations'];
        $lifecycleHandler = $lifecycle['handler'];
        if (!array_is_list($operations) || array_diff($operations, array_column(LifecycleOperation::cases(), 'value'))
            || count(array_unique($operations)) !== count($operations)
            || (null !== $lifecycleHandler && (!is_string($lifecycleHandler) || '' === $lifecycleHandler))
            || ([] !== $operations && null === $lifecycleHandler)) {
            throw new \InvalidArgumentException('Lifecycle operations require a host handler and an explicit, distinct operation list.');
        }
        $lifecycleRef = null === $lifecycleHandler || [] === $operations ? null : service($lifecycleHandler);
        $services->set(LifecycleActions::class)->args([service('security.authorization_checker'), $operations]);
        $services->set(LifecycleVoter::class)
            ->args([service('novora_user_center.configuration'), service('security.access.decision_manager'), $lifecycleRef, $operations])
            ->tag('security.voter');
        $services->set(LifecycleActivityRecorder::class)
            ->args([null === $activityReader ? null : service(ActivityStore::class), null === $activityReader ? null : service($activity['identity_resolver']), service('logger')->nullOnInvalid()]);
        $services->set(LifecycleController::class)
            ->args([service(UserDirectoryInterface::class), service('novora_user_center.configuration'), service(AccountActions::class), service(LifecycleActions::class), service(LifecycleActivityRecorder::class), service('twig'), service('security.firewall.map'), $lifecycleRef, null === $lifecycleRef ? null : service('security.csrf.token_manager')])
            ->tag('controller.service_arguments');
        $securityCenter = $config['security_center'];
        $centerAccess = null;
        if ($securityCenter['enabled']) {
            $services->set(SecurityCenterAccess::class)
                ->args([service('novora_user_center.configuration'), service('security.authorization_checker'), $sessionAdmin]);
            $centerAccess = service(SecurityCenterAccess::class);
            $services->set(SecurityCenterReader::class)
                ->args([service('novora_user_center.configuration'), service(UserDirectoryInterface::class), $centerAccess, null === $activityReader ? null : service(ActivityStore::class), null === $riskListener ? null : service(RiskStore::class), null === $sessionAdmin ? null : service(SessionStore::class), $securityCenter['list_limit'], service('logger')->nullOnInvalid()]);
            $services->set(SecurityCenterController::class)
                ->args([service('novora_user_center.configuration'), $centerAccess, service(SecurityCenterReader::class), service(UserDirectoryInterface::class), $securityCenter['list_limit'], service('twig')])
                ->tag('controller.service_arguments');
        }
        $services->set(DirectoryController::class)
            ->args([service(UserDirectoryInterface::class), service('novora_user_center.configuration'), service('security.authorization_checker'), service('twig'), service(AccountActions::class), $activityReader, $avatarPresenter, service(LifecycleActions::class), $sessionAdmin, $centerAccess])
            ->tag('controller.service_arguments');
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
