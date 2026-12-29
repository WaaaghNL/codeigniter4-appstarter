<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\ForbiddenException;
use App\Exceptions\InvalidUserInputException;
use App\Exceptions\UserNotSavedException;
use App\Libraries\UserManagementPolicy;
use App\Libraries\UserManager;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;

/**
 * Gebruikersbeheer. De regels staan in UserManagementPolicy, het opslaan in UserManager.
 */
class ShieldAdminController extends BaseController
{
    protected UserModel $userModel;
    private readonly UserManagementPolicy $policy;
    private readonly UserManager $userManager;

    public function __construct()
    {
        $this->userModel   = auth()->getProvider();
        $this->policy      = new UserManagementPolicy();
        $this->userManager = new UserManager($this->userModel, $this->policy);
    }

    /**
     * Lijst gebruikers
     */
    public function index(): string
    {
        $actor = auth()->user();
        $this->policy->assertCanList($actor);

        $users = $this->userModel->withIdentities()->withGroups()->withPermissions()->findAll();

        return view('shield/index', [
            'canCreate' => $this->policy->canCreate($actor),
            'rows'      => array_map(fn (User $user): array => [
                'user'            => $user,
                'canEdit'         => $this->policy->canEdit($actor, $user),
                'canChangeGroups' => $this->policy->canChangeGroups($actor, $user),
                'canDelete'       => $this->policy->canDelete($actor, $user),
            ], $users),
        ]);
    }

    /**
     * Toon formulier gebruiker toevoegen
     */
    public function create(): string
    {
        $this->policy->assertCanCreate(auth()->user());

        return view('shield/create', ['input' => [], 'errors' => []]);
    }

    /**
     * Opslaan nieuwe gebruiker
     */
    public function store(): ResponseInterface
    {
        $input = $this->accountInput();

        return $this->save(
            fn () => $this->userManager->create(auth()->user(), $input),
            static fn (array $errors): string => view('shield/create', ['input' => array_filter($input, is_string(...)), 'errors' => $errors]),
        );
    }

    /**
     * Bewerkformulier
     */
    public function edit(string $id): string
    {
        $actor = auth()->user();
        $this->policy->assertCanEditUsers($actor);
        $user = $this->userManager->findOrFail($this->userId($id));
        $this->policy->assertCanEdit($actor, $user);

        return $this->editForm($user, ['username' => $user->username, 'email' => $user->email]);
    }

    /**
     * Opslaan wijzigingen
     */
    public function update(string $id): ResponseInterface
    {
        $this->policy->assertCanEditUsers(auth()->user());
        $userId = $this->userId($id);
        $input  = $this->accountInput();

        return $this->save(
            fn () => $this->userManager->update(auth()->user(), $userId, $input),
            fn (array $errors): string => $this->editForm($this->userManager->findOrFail($userId), array_filter($input, is_string(...)), $errors),
        );
    }

    /**
     * Verwijderen gebruiker
     */
    public function delete(string $id): ResponseInterface
    {
        $this->policy->assertCanDeleteUsers(auth()->user());
        $userId = $this->userId($id);

        return $this->save(
            fn () => $this->userManager->delete(auth()->user(), $userId),
            static fn (array $errors): string => view('shield/error', ['errors' => $errors]),
        );
    }

    /**
     * Alleen groepen aanpassen
     */
    public function permissions(string $id): string
    {
        $actor = auth()->user();
        $this->policy->assertCanEditUsers($actor);
        $user = $this->userManager->findOrFail($this->userId($id));
        $this->policy->assertCanChangeGroups($actor, $user);

        return $this->permissionsForm($user);
    }

    /**
     * Groepen opslaan
     */
    public function savePermissions(string $id): ResponseInterface
    {
        $this->policy->assertCanEditUsers(auth()->user());
        $userId = $this->userId($id);
        $groups = $this->request->getPost('groups');

        return $this->save(
            fn () => $this->userManager->setGroups(auth()->user(), $userId, $groups),
            fn (array $errors): string => $this->permissionsForm($this->userManager->findOrFail($userId), $errors),
        );
    }

    /**
     * Voert de wijziging uit. Toont bij een fout het formulier opnieuw, met de foutmeldingen.
     *
     * @param callable(): void                           $change
     * @param callable(array<array-key, string>): string $showForm
     *
     * @throws ForbiddenException|PageNotFoundException
     */
    private function save(callable $change, callable $showForm): ResponseInterface
    {
        try {
            $change();
        } catch (InvalidUserInputException $e) {
            return $this->response
                ->setStatusCode(ResponseInterface::HTTP_UNPROCESSABLE_ENTITY)
                ->setBody($showForm($e->getErrors()));
        } catch (UserNotSavedException $e) {
            return $this->response
                ->setStatusCode(ResponseInterface::HTTP_SERVICE_UNAVAILABLE)
                ->setBody($showForm([$e->getMessage()]));
        }

        return redirect()->to('/shield');
    }

    /**
     * @return array<string, mixed>
     */
    private function accountInput(): array
    {
        return [
            'username' => $this->request->getPost('username'),
            'email'    => $this->request->getPost('email'),
            'password' => $this->request->getPost('password'),
        ];
    }

    /**
     * De route laat alleen cijfers toe, maar het getal kan te groot zijn.
     *
     * @throws PageNotFoundException
     */
    private function userId(string $id): int
    {
        $userId = filter_var(ltrim($id, '0'), FILTER_VALIDATE_INT);

        return $userId === false ? throw PageNotFoundException::forPageNotFound() : $userId;
    }

    /**
     * @param array<string, mixed>     $input
     * @param array<array-key, string> $errors
     */
    private function editForm(User $user, array $input, array $errors = []): string
    {
        return view('shield/edit', ['user' => $user, 'input' => $input, 'errors' => $errors]);
    }

    /**
     * @param array<array-key, string> $errors
     */
    private function permissionsForm(User $user, array $errors = []): string
    {
        return view('shield/permissions', [
            'user'            => $user,
            'availableGroups' => $this->policy->assignableGroups(auth()->user()),
            'errors'          => $errors,
        ]);
    }
}
