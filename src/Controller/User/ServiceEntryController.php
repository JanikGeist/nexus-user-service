<?php

namespace App\Controller\User;

use App\Entity\ServiceEntry;
use App\Http\FieldValidationException;
use App\Http\RequestBody;
use App\Repository\ServiceEntryRepository;
use App\View\ServiceEntryView;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ServiceEntryController extends AbstractController
{
    private const FIELDS = ['slug', 'label', 'minRole', 'healthUrl', 'url'];
    private const REQUIRED = ['slug', 'label', 'minRole'];

    public function __construct(
        private ServiceEntryRepository $serviceEntryRepository,
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * Returns the card fields for regular users, full details for admins.
     */
    #[Route('/service-entries', name: 'nexus_service_entries_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $entries = $this->serviceEntryRepository->findBy([], ['label' => 'ASC']);
        $view = $this->isGranted('ROLE_ADMIN') ? ServiceEntryView::full(...) : ServiceEntryView::card(...);

        return $this->json(['items' => array_map($view, $entries)]);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/service-entries', name: 'nexus_service_entries_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = RequestBody::fields($request, self::FIELDS, self::REQUIRED);
        self::validate($data);

        $entry = new ServiceEntry();
        $this->apply($entry, $data);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $this->json(ServiceEntryView::full($entry), 201);
    }

    /** Partial update: absent fields stay unchanged; `null` clears `healthUrl` / `url`. */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/service-entries/{id}', name: 'nexus_service_entries_update', methods: ['PATCH'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $entry = $this->findOr404($id);
        $data = RequestBody::fields($request, self::FIELDS);
        self::validate($data);

        $this->apply($entry, $data);
        $this->entityManager->flush();

        return $this->json(ServiceEntryView::full($entry));
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/service-entries/{id}', name: 'nexus_service_entries_delete', methods: ['DELETE'])]
    public function delete(int $id): JsonResponse
    {
        $entry = $this->findOr404($id);
        $this->entityManager->remove($entry);
        $this->entityManager->flush();

        return $this->json(null, 204);
    }

    private function findOr404(int $id): ServiceEntry
    {
        return $this->serviceEntryRepository->find($id)
            ?? throw $this->createNotFoundException('Service entry not found');
    }

    /** @param array<string, mixed> $data */
    private function apply(ServiceEntry $entry, array $data): void
    {
        if (array_key_exists('slug', $data)) {
            $entry->setSlug($data['slug']);
        }
        if (array_key_exists('label', $data)) {
            $entry->setLabel($data['label']);
        }
        if (array_key_exists('minRole', $data)) {
            $entry->setMinRole($data['minRole']);
        }
        if (array_key_exists('healthUrl', $data)) {
            $entry->setHealthUrl($data['healthUrl']);
        }
        if (array_key_exists('url', $data)) {
            $entry->setUrl($data['url']);
        }
    }

    /** @param array<string, mixed> $data */
    private static function validate(array $data): void
    {
        $errors = [];
        foreach (['slug', 'label', 'minRole'] as $field) {
            if (array_key_exists($field, $data) && (!is_string($data[$field]) || trim($data[$field]) === '')) {
                $errors[] = ['field' => $field, 'message' => sprintf('%s must be a non-empty string', $field)];
            }
        }
        if (isset($data['minRole']) && is_string($data['minRole']) && !str_starts_with($data['minRole'], 'ROLE_')) {
            $errors[] = ['field' => 'minRole', 'message' => 'minRole must start with ROLE_'];
        }
        foreach (['healthUrl', 'url'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && !is_string($data[$field])) {
                $errors[] = ['field' => $field, 'message' => sprintf('%s must be a string or null', $field)];
            }
        }
        if ($errors !== []) {
            throw new FieldValidationException($errors);
        }
    }
}
