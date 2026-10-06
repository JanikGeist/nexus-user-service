<?php

namespace App\Controller\User;

use App\Entity\ServiceEntry;
use App\Repository\ServiceEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ServiceEntryController extends AbstractController
{
    public function __construct(
        private ServiceEntryRepository $serviceEntryRepository,
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * Returns slug + label for regular users, full details for admins.
     */
    #[Route('/service-entries', name: 'nexus_service_entries_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $entries = $this->serviceEntryRepository->findBy([], ['label' => 'ASC']);

        $isAdmin = $this->isGranted('ROLE_ADMIN');

        return $this->json([
            'service_entries' => array_map(
                fn (ServiceEntry $e) => $isAdmin ? $this->serializeFull($e) : [
                    'slug' => $e->getSlug(),
                    'label' => $e->getLabel(),
                    'health_url' => $e->getHealthUrl(),
                    'url' => $e->getUrl(),
                ],
                $entries,
            ),
        ]);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/service-entries', name: 'nexus_service_entries_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = $request->toArray();

        if (empty($data['slug']) || empty($data['label']) || empty($data['min_role'])) {
            throw new BadRequestHttpException('slug, label, and min_role are required');
        }

        $entry = new ServiceEntry();
        $entry->setSlug($data['slug']);
        $entry->setLabel($data['label']);
        $entry->setMinRole($data['min_role']);
        $entry->setHealthUrl($data['health_url'] ?? null);
        $entry->setUrl($data['url'] ?? null);

        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $this->json($this->serializeFull($entry), 201);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/service-entries/{id}', name: 'nexus_service_entries_update', methods: ['PUT'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $entry = $this->serviceEntryRepository->find($id);
        if ($entry === null) {
            throw $this->createNotFoundException('Service entry not found');
        }

        $data = $request->toArray();

        if (isset($data['slug'])) {
            $entry->setSlug($data['slug']);
        }
        if (isset($data['label'])) {
            $entry->setLabel($data['label']);
        }
        if (isset($data['min_role'])) {
            $entry->setMinRole($data['min_role']);
        }
        if (array_key_exists('health_url', $data)) {
            $entry->setHealthUrl($data['health_url']);
        }
        if (array_key_exists('url', $data)) {
            $entry->setUrl($data['url']);
        }

        $this->entityManager->flush();

        return $this->json($this->serializeFull($entry));
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/service-entries/{id}', name: 'nexus_service_entries_delete', methods: ['DELETE'])]
    public function delete(int $id): JsonResponse
    {
        $entry = $this->serviceEntryRepository->find($id);
        if ($entry === null) {
            throw $this->createNotFoundException('Service entry not found');
        }

        $this->entityManager->remove($entry);
        $this->entityManager->flush();

        return $this->json(null, 204);
    }

    private function serializeFull(ServiceEntry $entry): array
    {
        return [
            'id' => $entry->getId(),
            'slug' => $entry->getSlug(),
            'label' => $entry->getLabel(),
            'min_role' => $entry->getMinRole(),
            'health_url' => $entry->getHealthUrl(),
            'url' => $entry->getUrl(),
            'created_at' => $entry->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
