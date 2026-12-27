<?php

namespace App\Tests\Unit\Repository;

use App\Entity\User;
use App\Repository\CollectionCardViewRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class CollectionCardViewRepositoryTest extends TestCase
{
    private CollectionCardViewRepository $repository;
    private QueryBuilder                 $qb;
    private User                         $user;

    protected function setUp(): void
    {
        $query = $this->createMock(Query::class);
        $query->method('getResult')->willReturn([]);

        $this->qb = $this->createMock(QueryBuilder::class);
        $this->qb->method('where')->willReturnSelf();
        $this->qb->method('andWhere')->willReturnSelf();
        $this->qb->method('orderBy')->willReturnSelf();
        $this->qb->method('setParameter')->willReturnSelf();
        $this->qb->method('expr')->willReturn(new Expr());
        $this->qb->method('getQuery')->willReturn($query);

        $this->repository = $this->getMockBuilder(CollectionCardViewRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['createQueryBuilder'])
            ->getMock();
        $this->repository->method('createQueryBuilder')->willReturn($this->qb);

        $this->user = new User();
    }

    #[DataProvider('invalidFiltersProvider')]
    public function testFindByUserWithFiltersRejectsInvalidInputsWith400(array $filters): void
    {
        $this->expectException(BadRequestHttpException::class);

        $this->repository->findByUserWithFilters($this->user, $filters);
    }

    public static function invalidFiltersProvider(): array
    {
        return [
            'subTypes array (#138-6)'         => [['subTypes' => ['SOLDIER']]],
            'cardReference array (#138-6)'    => [['cardReference' => ['ALT']]],
            'name array (#138-6)'             => [['name' => ['Sierra']]],
            'cardType array (#138-6)'         => [['cardType' => ['CHARACTER']]],
            'variation array (#138-6)'        => [['variation' => ['standard']]],
            'cardSet nested 2D array'         => [['cardSet' => [['CORE']]]],
            'faction nested 2D array'         => [['faction' => [['AX']]]],
            'rarity nested 2D array'          => [['rarity' => [['COMMON']]]],
            'cardSet exceeds max items'       => [['cardSet' => array_fill(0, 51, 'CORE')]],
            'name with null byte'             => [['name' => "Sierra\0"]],
            'subTypes with null byte'         => [['subTypes' => "SOLDIER\0"]],
            'cardSet with null byte'          => [['cardSet' => ["CORE\0"]]],
            'name with invalid UTF-8'         => [['name' => "\xFF\xFE"]],
            'name exceeds max length'         => [['name' => str_repeat('a', 256)]],
            'isFoil array'                    => [['isFoil' => ['true']]],
            'isFoil invalid string'           => [['isFoil' => 'not-a-bool']],
            'isBanned array'                  => [['isBanned' => ['false']]],
            'isSuspended with null byte'      => [['isSuspended' => "true\0"]],
            'mainCost indexed array'          => [['mainCost' => ['2']]],
            'mainCost unknown operator'       => [['mainCost' => ['eq' => '2']]],
            'mainCost nested gte array'       => [['mainCost' => ['gte' => ['2']]]],
            'mainCost nested between array'   => [['mainCost' => ['between' => ['1..3']]]],
            'mainCost bad between format'     => [['mainCost' => ['between' => '1-3']]],
            'mainCost non-numeric scalar'     => [['mainCost' => 'abc']],
            'mainCost smallint overflow pos'  => [['mainCost' => '32768']],
            'mainCost smallint overflow neg'  => [['mainCost' => '-32769']],
            'mainCost huge integer overflow'  => [['mainCost' => '999999999999999999999']],
            'recallCost gte overflow'         => [['recallCost' => ['gte' => '99999']]],
            'oceanPower between overflow'     => [['oceanPower' => ['between' => '1..99999']]],
        ];
    }

    public function testFindByUserWithFiltersAcceptsValidFilters(): void
    {
        $result = $this->repository->findByUserWithFilters($this->user, [
            'cardSet'       => ['CORE', 'ALIZE'],
            'faction'       => 'AX',
            'rarity'        => ['COMMON', 'RARE'],
            'cardReference' => 'ALT_CORE',
            'name'          => 'Sierra',
            'cardType'      => 'CHARACTER',
            'variation'     => 'standard',
            'subTypes'      => 'SOLDIER',
            'isFoil'        => 'true',
            'isBanned'      => '0',
            'isSuspended'   => false,
            'mainCost'      => '3',
            'recallCost'    => ['gte' => '1', 'lte' => '5'],
            'oceanPower'    => ['between' => '0..10'],
            'mountainPower' => ['gt' => '0'],
            'forestPower'   => ['lt' => '8'],
        ]);

        $this->assertSame([], $result);
    }
}
