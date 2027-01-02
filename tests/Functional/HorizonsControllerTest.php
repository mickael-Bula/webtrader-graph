<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Instrument;
use App\Entity\User;
use App\Enum\InstrumentType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HorizonsControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testLeDashboardMeneAuxHorizonsEtInversement(): void
    {
        $this->persist($this->instrument('^FCHI', 'CAC 40', InstrumentType::INDEX));
        $this->logIn();

        $this->client->request('GET', '/');
        $this->client->clickLink('Horizons');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Un actif, trois horizons');
        self::assertSelectorTextSame('nav [aria-current="page"]', 'Horizons');

        $this->client->clickLink('Dashboard');

        self::assertSelectorExists('[data-controller="dashboard"]');
    }

    public function testProposeLesIndicesEtLesMatieresPremieresSurTroisHorizons(): void
    {
        $this->persist(
            $this->instrument('^FCHI', 'CAC 40', InstrumentType::INDEX),
            $this->instrument('LVC.PA', 'LVC', InstrumentType::ETF),
            $this->instrument('^GDAXI', 'DAX', InstrumentType::INDEX),
            $this->instrument('^IBEX', 'IBEX', InstrumentType::INDEX)->setIsActive(false),
            $this->instrument('GC=F', 'Or', InstrumentType::COMMODITY)->setCurrency('USD'),
            $this->instrument('EURUSD=X', 'EUR/USD', InstrumentType::CURRENCY)->setCurrency('USD'),
        );
        $this->logIn();

        $crawler = $this->client->request('GET', '/horizons');

        self::assertSame(['^FCHI', '^GDAXI', 'GC=F'], $crawler->filter('[data-horizons-target="index"]')->extract(['data-horizons-symbol-param']));
        self::assertSelectorTextSame('[data-horizons-target="index"][aria-pressed="true"]', 'CAC 40');
        self::assertSelectorTextSame('[data-horizons-symbol-param="GC=F"]', 'Or ($)');
        self::assertSame(['15 min', '1 h', '1 jour'], $crawler->filter('section h2')->extract(['_text']));
        self::assertSame(['quarter', 'hour', 'day'], $crawler->filter('[data-horizons-target="chart"]')->extract(['data-horizon']));
        self::assertSelectorExists('main[data-horizons-quotes-url-value="/api/quotes/SYMBOL"]');
        self::assertSelectorExists('main[data-horizons-intraday-url-value="/api/quotes/SYMBOL/intraday"]');
        self::assertSelectorExists('main[data-horizons-drawings-url-value="/api/drawings/SYMBOL"]');
    }

    #[TestWith(['GC=F', 'Or ($)'], 'actif proposé')]
    #[TestWith(['LVC.PA', 'CAC 40'], 'actif suivi mais non proposé')]
    #[TestWith(['INCONNU', 'CAC 40'], 'symbole inconnu')]
    public function testOuvreLActifDemandeOuLePremier(string $symbol, string $expected): void
    {
        $this->persist(
            $this->instrument('^FCHI', 'CAC 40', InstrumentType::INDEX),
            $this->instrument('LVC.PA', 'LVC', InstrumentType::ETF),
            $this->instrument('GC=F', 'Or', InstrumentType::COMMODITY)->setCurrency('USD'),
        );
        $this->logIn();

        $crawler = $this->client->request('GET', '/horizons', ['symbol' => $symbol]);

        self::assertResponseIsSuccessful();
        self::assertSame([$expected], $crawler->filter('[data-horizons-target="index"][aria-pressed="true"]')->extract(['_text']));
    }

    public function testExpliqueLAbsenceDActif(): void
    {
        $this->logIn();

        $this->client->request('GET', '/horizons');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Aucun actif à afficher');
        self::assertSelectorNotExists('[data-horizons-target="chart"]');
    }

    public function testUnVisiteurEstRenvoyeVersLaConnexion(): void
    {
        $this->client->request('GET', '/horizons');

        self::assertResponseRedirects('/connexion');
    }

    private function instrument(string $symbol, string $name, InstrumentType $type): Instrument
    {
        return (new Instrument())->setSymbol($symbol)->setName($name)->setType($type);
    }

    private function logIn(): void
    {
        $user = (new User())->setEmail('trader@example.com')->setPassword('inutilisé');
        $this->persist($user);
        $this->client->loginUser($user);
    }

    private function persist(object ...$entities): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        foreach ($entities as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();
    }
}
