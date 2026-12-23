<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ChartDrawings;
use App\Entity\Instrument;
use App\Entity\User;
use App\Repository\ChartDrawingsRepository;
use App\Repository\InstrumentRepository;
use App\Service\Dashboard\DrawingValidator;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Lit et enregistre les tracés de l'utilisateur sur le graphique d'un actif.
 *
 * Chaque réponse donne la révision des tracés, que le navigateur renvoie avec son enregistrement : s'ils ont changé
 * entre-temps (autre poste, autre onglet), l'envoi est refusé au lieu de les écraser. La révision 0 signifie que rien n'a
 * jamais été enregistré.
 */
#[Route('/api/drawings/{symbol}')]
final class ChartDrawingsController extends AbstractController
{
    public const CSRF_TOKEN_ID = 'chart-drawings';
    public const CSRF_HEADER = 'X-CSRF-Token';

    public function __construct(
        private readonly InstrumentRepository $instrumentRepository,
        private readonly ChartDrawingsRepository $chartDrawingsRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly DrawingValidator $drawingValidator,
    ) {
    }

    #[Route('', name: 'app_chart_drawings', methods: ['GET'])]
    public function show(string $symbol, #[CurrentUser] User $user): JsonResponse
    {
        $instrument = $this->findInstrument($symbol);
        if (null === $instrument) {
            return $this->unknownInstrument($symbol);
        }

        $chartDrawings = $this->chartDrawingsRepository->findForOwner($user, $instrument);

        return $this->json([
            'revision' => $chartDrawings?->getVersion() ?? 0,
            'drawings' => $chartDrawings?->getDrawings() ?? [],
        ]);
    }

    /**
     * Remplace toute la liste. Corps attendu : { "revision": révision connue du navigateur, "drawings": [...] }.
     */
    #[Route('', name: 'app_chart_drawings_save', methods: ['PUT'])]
    public function save(string $symbol, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->headers->get(self::CSRF_HEADER))) {
            return $this->error('La page a expiré : rechargez-la.', Response::HTTP_FORBIDDEN);
        }

        $instrument = $this->findInstrument($symbol);
        if (null === $instrument) {
            return $this->unknownInstrument($symbol);
        }

        try {
            $content = $request->toArray();
        } catch (JsonException) {
            return $this->error('Le contenu envoyé est illisible.', Response::HTTP_BAD_REQUEST);
        }

        $revision = $content['revision'] ?? null;
        if (!\is_int($revision)) {
            return $this->error('La révision des tracés est absente ou invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $drawings = $this->drawingValidator->validate($content['drawings'] ?? null);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $chartDrawings = $this->chartDrawingsRepository->findForOwner($user, $instrument);
        if ($revision !== ($chartDrawings?->getVersion() ?? 0)) {
            return $this->conflict();
        }

        if (null === $chartDrawings) {
            $chartDrawings = (new ChartDrawings())->setOwner($user)->setInstrument($instrument);
            $this->entityManager->persist($chartDrawings);
        }
        $chartDrawings->setDrawings($drawings);

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException|UniqueConstraintViolationException) {
            // Un autre envoi est passé entre la lecture et l'écriture
            return $this->conflict();
        }

        return $this->json(['revision' => $chartDrawings->getVersion()]);
    }

    private function findInstrument(string $symbol): ?Instrument
    {
        return $this->instrumentRepository->findOneBy(['symbol' => $symbol, 'isActive' => true]);
    }

    private function unknownInstrument(string $symbol): JsonResponse
    {
        return $this->error(sprintf('Aucun instrument actif avec le symbole « %s ».', $symbol), Response::HTTP_NOT_FOUND);
    }

    private function conflict(): JsonResponse
    {
        return $this->error('Les tracés ont été modifiés ailleurs : rechargez la page.', Response::HTTP_CONFLICT);
    }

    private function error(string $message, int $status): JsonResponse
    {
        return $this->json(['error' => $message], $status);
    }
}
