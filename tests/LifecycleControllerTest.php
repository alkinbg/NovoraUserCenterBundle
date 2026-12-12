<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Account\AccountActions;
use Novora\UserCenterBundle\Controller\LifecycleController;
use Novora\UserCenterBundle\Directory\DirectoryAccess;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Directory\UserRecord;
use Novora\UserCenterBundle\Lifecycle\LifecycleAction;
use Novora\UserCenterBundle\Lifecycle\LifecycleActions;
use Novora\UserCenterBundle\Lifecycle\LifecycleActivityRecorder;
use Novora\UserCenterBundle\Lifecycle\LifecycleConflictException;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;
use Novora\UserCenterBundle\Lifecycle\LifecycleTargetCommand;
use Novora\UserCenterBundle\Lifecycle\UserLifecycleFormInterface;
use Novora\UserCenterBundle\Lifecycle\UserLifecycleHandlerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\Form\FormConfigInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class LifecycleControllerTest extends TestCase
{
    public function testDisabledOperationDoesNotReachHandlerOrDirectory(): void
    {
        $handler = $this->createStub(UserLifecycleHandlerInterface::class);
        $forms = $this->createMock(UserLifecycleFormInterface::class);
        $forms->expects(self::never())->method('createForm');
        $forms->expects(self::never())->method('toCommand');
        $directory = $this->createMock(UserDirectoryInterface::class);
        $directory->expects(self::never())->method('find');
        $controller = $this->controller($handler, $forms, $directory, []);
        $this->expectException(NotFoundHttpException::class);

        $controller->manage($this->request('GET'), 'delete', $this->createStub(UrlGeneratorInterface::class));
    }

    public function testInvalidCsrfDoesNotReachForm(): void
    {
        $handler = $this->createStub(UserLifecycleHandlerInterface::class);
        $forms = $this->createMock(UserLifecycleFormInterface::class);
        $forms->expects(self::never())->method('createForm');
        $forms->expects(self::never())->method('toCommand');
        $controller = $this->controller($handler, $forms, $this->directory(), ['delete'], false);
        $this->expectException(AccessDeniedException::class);

        $controller->manage($this->request('POST', ['confirm_delete' => 'yes']), 'delete', $this->createStub(UrlGeneratorInterface::class));
    }

    /** @return iterable<string, array{string, array<string, string>, int}> */
    public static function noWriteCases(): iterable
    {
        yield 'GET is read-only' => ['GET', [], 200];
        yield 'missing confirmation' => ['POST', [], 422];
        yield 'incorrect confirmation' => ['POST', ['confirm_delete' => 'no'], 422];
    }

    /** @param array<string, string> $body */
    #[DataProvider('noWriteCases')]
    public function testDeletionDoesNotWriteWithoutPostAndExplicitConfirmation(string $method, array $body, int $expected): void
    {
        $handler = $this->createMock(UserLifecycleHandlerInterface::class);
        $forms = $this->createMock(UserLifecycleFormInterface::class);
        $forms->expects(self::once())->method('createForm')->willReturn($this->validForm());
        $forms->expects(self::never())->method('toCommand');
        $handler->expects(self::never())->method('execute');
        $controller = $this->controller($handler, $forms, $this->directory(), ['delete']);

        self::assertSame($expected, $controller->manage($this->request($method, $body), 'delete', $this->createStub(UrlGeneratorInterface::class))->getStatusCode());
    }

    public function testConfirmedDeletionRedirectsOnlyAfterCommit(): void
    {
        $handler = $this->createMock(UserLifecycleHandlerInterface::class);
        $form = $this->validForm();
        $forms = $this->createMock(UserLifecycleFormInterface::class);
        $command = new LifecycleTargetCommand(LifecycleOperation::Delete, '2');
        $forms->expects(self::once())->method('createForm')->willReturn($form);
        $forms->expects(self::once())->method('toCommand')->with(
            self::callback(static fn (LifecycleAction $action): bool => LifecycleOperation::Delete === $action->operation && '2' === $action->target?->id),
            $form,
        )->willReturn($command);
        $handler->expects(self::once())->method('execute')->with(self::isInstanceOf(InMemoryUser::class), self::identicalTo($command))->willReturn('2');
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::once())->method('generate')->with('novora_user_center_index')->willReturn('/admin/users');
        $response = $this->controller($handler, $forms, $this->directory(), ['delete'])->manage($this->request('POST', ['confirm_delete' => 'yes']), 'delete', $urls);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/users', $response->headers->get('Location'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testConflictDoesNotExposeHostExceptionMessage(): void
    {
        $handler = $this->createMock(UserLifecycleHandlerInterface::class);
        $forms = $this->createStub(UserLifecycleFormInterface::class);
        $forms->method('createForm')->willReturn($this->validForm());
        $forms->method('toCommand')->willReturn(new LifecycleTargetCommand(LifecycleOperation::Delete, '2'));
        $handler->expects(self::once())->method('execute')->willThrowException(new LifecycleConflictException('internal fixture details'));
        $response = $this->controller($handler, $forms, $this->directory(), ['delete'])->manage($this->request('POST', ['confirm_delete' => 'yes']), 'delete', $this->createStub(UrlGeneratorInterface::class));

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('conflict', $response->getContent());
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    /** @return iterable<string, array{LifecycleOperation, string}> */
    public static function mismatchedCommands(): iterable
    {
        yield 'different target' => [LifecycleOperation::Delete, '3'];
        yield 'different operation' => [LifecycleOperation::Disable, '2'];
    }

    #[DataProvider('mismatchedCommands')]
    public function testMappedCommandCannotChangeAuthorizedTargetOrOperation(LifecycleOperation $operation, string $id): void
    {
        $handler = $this->createMock(UserLifecycleHandlerInterface::class);
        $handler->expects(self::never())->method('execute');
        $forms = $this->createStub(UserLifecycleFormInterface::class);
        $forms->method('createForm')->willReturn($this->validForm());
        $forms->method('toCommand')->willReturn(new LifecycleTargetCommand($operation, $id));
        $this->expectException(\LogicException::class);

        $this->controller($handler, $forms, $this->directory(), ['delete'])->manage($this->request('POST', ['confirm_delete' => 'yes']), 'delete', $this->createStub(UrlGeneratorInterface::class));
    }

    public function testInvalidFormNeverMapsOrExecutesACommand(): void
    {
        $handler = $this->createMock(UserLifecycleHandlerInterface::class);
        $handler->expects(self::never())->method('execute');
        $forms = $this->createMock(UserLifecycleFormInterface::class);
        $forms->expects(self::once())->method('createForm')->willReturn($this->validForm(false));
        $forms->expects(self::never())->method('toCommand');

        self::assertSame(422, $this->controller($handler, $forms, $this->directory(), ['delete'])->manage($this->request('POST', ['confirm_delete' => 'yes']), 'delete', $this->createStub(UrlGeneratorInterface::class))->getStatusCode());
    }

    /** @param list<string> $operations */
    private function controller(UserLifecycleHandlerInterface $handler, UserLifecycleFormInterface $forms, UserDirectoryInterface $directory, array $operations, bool $validCsrf = true): LifecycleController
    {
        $configuration = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']]);
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => 'IS_IMPERSONATOR' !== $attribute);
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null), 'main', ['ROLE_USER_CENTER_ADMIN']));
        $firewalls = $this->createStub(FirewallMap::class);
        $firewalls->method('getFirewallConfig')->willReturn(new FirewallConfig('main', 'fixture_checker'));
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn($validCsrf);
        $csrf->method('getToken')->willReturn(new CsrfToken('fixture', 'fixture'));
        $twig = new Environment(new ArrayLoader(['@NovoraUserCenter/lifecycle/manage.html.twig' => '{% if conflict %}conflict{% else %}form{% endif %}']));

        return new LifecycleController(
            $directory,
            $configuration,
            new AccountActions(new DirectoryAccess($configuration, $authorization), $authorization, $tokens, null, null),
            new LifecycleActions($authorization, $operations),
            new LifecycleActivityRecorder(null, null, null),
            $twig,
            $firewalls,
            $handler,
            $forms,
            $csrf,
        );
    }

    private function directory(): UserDirectoryInterface
    {
        $directory = $this->createStub(UserDirectoryInterface::class);
        $directory->method('find')->willReturn(new UserRecord('2', []));

        return $directory;
    }

    /** @param array<string, string> $body */
    private function request(string $method, array $body = []): Request
    {
        $request = Request::create('/admin/users/lifecycle/delete?id=2', $method, 'POST' === $method ? $body + ['_novora_lifecycle_csrf' => 'fixture', 'lifecycle' => ['_token' => 'fixture']] : []);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function validForm(bool $valid = true): FormInterface
    {
        $config = $this->createStub(FormConfigInterface::class);
        $config->method('getMethod')->willReturn('POST');
        $config->method('getOption')->willReturnCallback(static fn (string $name): bool => 'csrf_protection' === $name);
        $form = $this->createStub(FormInterface::class);
        $form->method('getName')->willReturn('lifecycle');
        $form->method('getConfig')->willReturn($config);
        $form->method('isSubmitted')->willReturn(true);
        $form->method('isValid')->willReturn($valid);
        $form->method('getExtraData')->willReturn([]);
        $form->method('createView')->willReturn(new FormView());

        return $form;
    }
}
