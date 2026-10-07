<?php

namespace App\Controller\User;

use App\Entity\User;
use App\Http\FieldValidationException;
use App\Http\RequestBody;
use App\Repository\UserRepository;
use App\Service\UserService;
use App\View\UserView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class UserController extends AbstractController
{
    private const MAX_PAGE_SIZE = 100;
    /** Far beyond any real list; keeps the row offset an integer. */
    private const MAX_PAGE = 1_000_000;

    public function __construct(
        private UserRepository $userRepository,
        private UserService $userService,
    ) {}

    /** The admin user list: a search UI with page numbers, so page-based (guidelines 2.5). */
    #[Route('/users', name: 'nexus_user_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = self::positiveInt($request, 'page', 1);
        if ($page > self::MAX_PAGE) {
            throw FieldValidationException::single('page', sprintf('page must not be greater than %d', self::MAX_PAGE));
        }
        $pageSize = self::positiveInt($request, 'pageSize', 20);
        if ($pageSize > self::MAX_PAGE_SIZE) {
            throw FieldValidationException::single('pageSize', sprintf('pageSize must not be greater than %d', self::MAX_PAGE_SIZE));
        }
        $search = trim((string) $request->query->get('search', ''));

        $result = $this->userRepository->findPage($search, $page, $pageSize);

        return $this->json([
            'items' => array_map(UserView::of(...), $result['items']),
            'total' => $result['total'],
            'page' => $page,
            'pageSize' => $pageSize,
        ]);
    }

    #[Route('/users', name: 'nexus_user_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = RequestBody::fields($request, UserService::CREATE_FIELDS, UserService::CREATE_REQUIRED);

        return $this->json(UserView::of($this->userService->createUser($data)), 201);
    }

    #[Route('/users/{id}', name: 'nexus_user_get', methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        return $this->json(UserView::of($this->findOr404($id)));
    }

    #[Route('/users/{id}', name: 'nexus_user_update', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        $user = $this->findOr404($id);
        $this->userService->updateUser($user, RequestBody::fields($request, UserService::UPDATE_FIELDS));

        return $this->json(UserView::of($user));
    }

    #[Route('/users/{id}', name: 'nexus_user_delete', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->userService->deleteUser($this->findOr404($id));

        return $this->json(null, 204);
    }

    private function findOr404(string $id): User
    {
        try {
            $user = $this->userRepository->find($id);
        } catch (\Throwable) {
            $user = null;
        }

        return $user ?? throw new NotFoundHttpException(sprintf('User "%s" not found', $id));
    }

    private static function positiveInt(Request $request, string $name, int $default): int
    {
        $raw = $request->query->get($name);
        if ($raw === null || $raw === '') {
            return $default;
        }
        if (!ctype_digit((string) $raw) || (int) $raw < 1) {
            throw FieldValidationException::single($name, sprintf('%s must be a positive integer', $name));
        }
        // An overlong number would saturate to PHP_INT_MAX and overflow the row offset.
        if (strlen((string) $raw) > 9) {
            throw FieldValidationException::single($name, sprintf('%s is too large', $name));
        }

        return (int) $raw;
    }
}
