<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ChartDrawings;
use App\Entity\Instrument;
use App\Entity\User;
use App\Enum\InstrumentType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ChartDrawingsControllerTest extends WebTestCase
{
    private const URL = '/api/drawings/%5EFCHI';
    private const SUPPORT = ['id' => 'a', 'type' => 'horizontal', 'price' => 7500.25];
    private const TREND = [
        'id' => 'b',
        'type' => 'trend',
        'points' => [['time' => '2026-12-01', 'price' => 8000.5], ['time' => '2026-12-08', 'price' => 8100.5]],
        'extendRight' => true,
    ];

    private KernelBrowser $client;
    private Instrument $cac;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->cac = (new Instrument())->setSymbol('^FCHI')->setName('CAC 40')->setType(InstrumentType::INDEX);
        $this->user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $this->persist($this->cac);
        $this->persist($this->user);
    }

    public function testSansEnregistrementLaRevisionEstZero(): void
    {
        $this->client->loginUser($this->user);

        $this->client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertSame(['revision' => 0, 'drawings' => []], $this->responseData());
    }

    public function testEnregistrePuisRelitLesTraces(): void
    {
        $token = $this->logInAndGetToken();

        $this->save(['revision' => 0, 'drawings' => [self::SUPPORT]], $token);
        self::assertResponseIsSuccessful();
        self::assertSame(['revision' => 1], $this->responseData());

        $this->save(['revision' => 1, 'drawings' => [self::TREND, self::SUPPORT]], $token);
        self::assertResponseIsSuccessful();
        self::assertSame(['revision' => 2], $this->responseData());

        $this->client->request('GET', self::URL);
        self::assertEquals(['revision' => 2, 'drawings' => [self::TREND, self::SUPPORT]], $this->responseData());
    }

    public function testToutEffacerGardeUneRevision(): void
    {
        $token = $this->logInAndGetToken();
        $this->save(['revision' => 0, 'drawings' => [self::SUPPORT]], $token);

        $this->save(['revision' => 1, 'drawings' => []], $token);

        $this->client->request('GET', self::URL);
        self::assertSame(['revision' => 2, 'drawings' => []], $this->responseData());
    }

    public function testUneAncienneRevisionNEcraseRien(): void
    {
        $token = $this->logInAndGetToken();
        $this->save(['revision' => 0, 'drawings' => [self::SUPPORT]], $token);

        // Un second onglet, ouvert avant ce premier enregistrement
        $this->save(['revision' => 0, 'drawings' => [self::TREND]], $token);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(['error' => 'Les tracés ont été modifiés ailleurs : rechargez la page.'], $this->responseData());
        $this->client->request('GET', self::URL);
        self::assertEquals(['revision' => 1, 'drawings' => [self::SUPPORT]], $this->responseData());
    }

    public function testChaqueUtilisateurASesTraces(): void
    {
        $other = (new User())->setEmail('autre@example.com')->setPassword('inutilisé');
        $this->persist($other);
        $this->persist((new ChartDrawings())->setOwner($other)->setInstrument($this->cac)->setDrawings([self::SUPPORT]));
        $this->client->loginUser($this->user);

        $this->client->request('GET', self::URL);

        self::assertSame(['revision' => 0, 'drawings' => []], $this->responseData());
    }

    public function testRefuseUnTraceInvalide(): void
    {
        $token = $this->logInAndGetToken();

        $this->save(['revision' => 0, 'drawings' => [['price' => -1] + self::SUPPORT]], $token);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['error' => 'Le tracé n° 1 est invalide.'], $this->responseData());
        $this->client->request('GET', self::URL);
        self::assertSame(['revision' => 0, 'drawings' => []], $this->responseData());
    }

    public function testRefuseUnEnvoiSansRevision(): void
    {
        $this->save(['drawings' => []], $this->logInAndGetToken());

        self::assertResponseStatusCodeSame(422);
    }

    public function testRefuseUnContenuIllisible(): void
    {
        $token = $this->logInAndGetToken();

        $this->client->request('PUT', self::URL, server: ['HTTP_X_CSRF_TOKEN' => $token], content: '{');

        self::assertResponseStatusCodeSame(400);
    }

    public function testRefuseUnEnvoiSansJetonValide(): void
    {
        $this->client->loginUser($this->user);

        $this->save(['revision' => 0, 'drawings' => []], 'faux');
        self::assertResponseStatusCodeSame(403);

        $this->client->jsonRequest('PUT', self::URL, ['revision' => 0, 'drawings' => []]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testSignaleUnActifInconnuOuInactif(): void
    {
        $token = $this->logInAndGetToken();

        $this->client->request('GET', '/api/drawings/INCONNU');
        self::assertResponseStatusCodeSame(404);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->createQuery('UPDATE '.Instrument::class.' i SET i.isActive = false')->execute();
        $this->save(['revision' => 0, 'drawings' => []], $token);
        self::assertResponseStatusCodeSame(404);
    }

    public function testUnVisiteurEstRenvoyeVersLaConnexion(): void
    {
        $this->client->request('GET', self::URL);

        self::assertResponseRedirects('/connexion');
    }

    /**
     * Le jeton est lu sur le dashboard, comme le fera le graphique.
     */
    private function logInAndGetToken(): string
    {
        $this->client->loginUser($this->user);

        return (string) $this->client->request('GET', '/')->filter('[data-controller="dashboard"]')->attr('data-dashboard-drawings-token-value');
    }

    /**
     * @param array<string, mixed> $content
     */
    private function save(array $content, string $token): void
    {
        $this->client->jsonRequest('PUT', self::URL, $content, ['HTTP_X_CSRF_TOKEN' => $token]);
    }

    /**
     * @return array<string, mixed>
     */
    private function responseData(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function persist(object $entity): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($entity);
        $entityManager->flush();
    }
}
