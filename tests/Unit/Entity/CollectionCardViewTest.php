<?php

namespace App\Tests\Unit\Entity;

use App\Entity\CollectionCardView;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

class CollectionCardViewTest extends TestCase
{
    private CollectionCardView $view;

    protected function setUp(): void
    {
        $this->view = new CollectionCardView();
    }

    public function testFillFromApiDataSetsAllFields(): void
    {
        $this->view->fillFromApiData([
            'set'       => ['reference' => 'COREKS'],
            'imagePath' => '/images/test.jpg',
            'variation' => 'standard',
            'cardGroup' => [
                'faction'    => ['code' => 'AX'],
                'rarity'     => ['reference' => 'COMMON'],
                'name'       => 'Test Card',
                'mainCost'   => 3,
                'recallCost' => 2,
                'cardType'   => ['reference' => 'CHARACTER'],
            ],
        ]);

        $this->assertSame('COREKS', $this->view->getCardSet());
        $this->assertSame('AX', $this->view->getFaction());
        $this->assertSame('COMMON', $this->view->getRarity());
        $this->assertSame('Test Card', $this->view->getName());
        $this->assertSame('/images/test.jpg', $this->view->getImagePath());
        $this->assertSame(3, $this->view->getMainCost());
        $this->assertSame(2, $this->view->getRecallCost());
        $this->assertSame('CHARACTER', $this->view->getCardType());
    }

    public function testFillFromApiDataWithLocalizedNameUsesRequestedLocale(): void
    {
        $this->view->fillFromApiData([
            'cardGroup' => ['name' => ['fr' => 'Carte Test', 'en' => 'Test Card']],
        ], 'en');

        $this->assertSame('Test Card', $this->view->getName());
    }

    public function testFillFromApiDataWithLocalizedNameFallsBackToFrench(): void
    {
        $this->view->fillFromApiData([
            'cardGroup' => ['name' => ['fr' => 'Carte Test']],
        ], 'de');

        $this->assertSame('Carte Test', $this->view->getName());
    }

    public function testFillFromApiDataWithLocalizedImagePath(): void
    {
        $this->view->fillFromApiData([
            'imagePath' => ['fr' => '/images/fr.jpg', 'en' => '/images/en.jpg'],
        ], 'en');

        $this->assertSame('/images/en.jpg', $this->view->getImagePath());
    }

    public function testFillFromApiDataWithEmptyDataUsesDefaults(): void
    {
        $this->view->fillFromApiData([]);

        $this->assertSame('', $this->view->getCardSet());
        $this->assertSame('', $this->view->getFaction());
        $this->assertSame('', $this->view->getRarity());
        $this->assertNull($this->view->getName());
        $this->assertNull($this->view->getImagePath());
        $this->assertNull($this->view->getMainCost());
        $this->assertNull($this->view->getRecallCost());
        $this->assertNull($this->view->getCardType());
    }

    public function testFillFromApiDataWithStringCardType(): void
    {
        $this->view->fillFromApiData([
            'cardGroup' => ['cardType' => 'SPELL'],
        ]);

        $this->assertSame('SPELL', $this->view->getCardType());
    }

    public function testFillFromApiDataCastsStringCostsToInt(): void
    {
        $this->view->fillFromApiData([
            'cardGroup' => ['mainCost' => '5', 'recallCost' => '0'],
        ]);

        $this->assertSame(5, $this->view->getMainCost());
        $this->assertSame(0, $this->view->getRecallCost());
    }

    public function testDefaultValues(): void
    {
        $this->assertSame(1, $this->view->getQuantity());
        $this->assertFalse($this->view->isFoil());
        $this->assertNull($this->view->getId());
        $this->assertInstanceOf(\DateTimeImmutable::class, $this->view->getCreatedAt());
        $this->assertNull($this->view->getUpdatedAt());
    }

    private function createSerializer(): Serializer
    {
        $metadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer      = new ObjectNormalizer(
            classMetadataFactory: $metadataFactory,
            propertyTypeExtractor: new ReflectionExtractor(),
        );

        return new Serializer([new DateTimeNormalizer(), $normalizer], [new JsonEncoder()]);
    }

    public function testSerializerIncludesIsFoilIsBannedIsSuspendedAndOmitsShortAliases(): void
    {
        $this->view->setCardReference('ALT_CORE_B_AX_01_C');
        $this->view->setQuantity(2);
        $this->view->setIsFoil(true);
        $this->view->setIsBanned(true);
        $this->view->setIsSuspended(false);

        $json = $this->createSerializer()->serialize($this->view, 'json', ['groups' => ['collection:read']]);
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('isFoil', $data);
        $this->assertArrayHasKey('isBanned', $data);
        $this->assertArrayHasKey('isSuspended', $data);
        $this->assertTrue($data['isFoil']);
        $this->assertTrue($data['isBanned']);
        $this->assertFalse($data['isSuspended']);

        $this->assertArrayNotHasKey('foil', $data);
        $this->assertArrayNotHasKey('banned', $data);
        $this->assertArrayNotHasKey('suspended', $data);
    }

    public function testDeserializerPopulatesIsFoilInWriteAndPatchGroups(): void
    {
        $serializer = $this->createSerializer();

        /** @var CollectionCardView $created */
        $created = $serializer->deserialize(
            json_encode(['cardReference' => 'ALT_CORE_B_AX_01_C', 'quantity' => 3, 'isFoil' => true], JSON_THROW_ON_ERROR),
            CollectionCardView::class,
            'json',
            ['groups' => ['collection:write']],
        );
        $this->assertTrue($created->isFoil());
        $this->assertTrue($created->getIsFoil());
        $this->assertSame(3, $created->getQuantity());

        /** @var CollectionCardView $patched */
        $patched = $serializer->deserialize(
            json_encode(['quantity' => 5, 'isFoil' => true], JSON_THROW_ON_ERROR),
            CollectionCardView::class,
            'json',
            ['groups' => ['collection:patch']],
        );
        $this->assertTrue($patched->isFoil());
        $this->assertSame(5, $patched->getQuantity());
    }
}
