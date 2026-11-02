<?php declare(strict_types=1);

namespace DataTypeGeometryTest\Module;

use CommonTest\AbstractHttpControllerTestCase;
use DataTypeGeometryTest\DataTypeGeometryTestTrait;

/**
 * Multi-geometries are stored and indexed for the data type "geometry".
 *
 * The form accepts them since the merge of the merge request #1, so check that
 * the server stores and indexes them, including the multipoint with
 * parenthesized points, that is normalized because the wkt parser does not
 * support it.
 */
class MultiGeometryTest extends AbstractHttpControllerTestCase
{
    use DataTypeGeometryTestTrait;

    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connection;

    protected array $createdItemIds = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $this->connection = $this->getServiceLocator()->get('Omeka\Connection');
    }

    public function tearDown(): void
    {
        foreach ($this->createdItemIds as $id) {
            try {
                $this->api()->delete('items', $id);
            } catch (\Throwable $e) {
            }
        }
        parent::tearDown();
    }

    protected function createItemWithGeometry(string $wkt): int
    {
        $easyMeta = $this->getServiceLocator()->get('Common\EasyMeta');
        $id = (int) $this->api()->create('items', [
            'dcterms:spatial' => [[
                'type' => 'geometry',
                'property_id' => $easyMeta->propertyId('dcterms:spatial'),
                '@value' => $wkt,
            ]],
        ])->getContent()->id();
        $this->createdItemIds[] = $id;
        return $id;
    }

    public function multiGeometryProvider(): array
    {
        return [
            'multipoint' => ['MULTIPOINT(0 0,1 1)', 'MULTIPOINT'],
            'multilinestring' => ['MULTILINESTRING((0 0,1 1),(2 2,3 3))', 'MULTILINESTRING'],
            'multipolygon' => ['MULTIPOLYGON(((0 0,1 0,1 1,0 0)),((2 2,3 2,3 3,2 2)))', 'MULTIPOLYGON'],
        ];
    }

    /**
     * @dataProvider multiGeometryProvider
     */
    public function testMultiGeometryIsStoredAndIndexed(string $wkt, string $type): void
    {
        $id = $this->createItemWithGeometry($wkt);

        $value = $this->connection->fetchOne(
            'SELECT `value` FROM `value` WHERE `resource_id` = :id AND `type` = "geometry"',
            ['id' => $id]
        );
        $this->assertSame($wkt, $value);

        $indexed = $this->connection->fetchOne(
            'SELECT ST_GeometryType(`value`) FROM `data_type_geometry` WHERE `resource_id` = :id',
            ['id' => $id]
        );
        $this->assertSame($type, strtoupper((string) $indexed));
    }

    public function testMultiPointWithParenthesizedPointsIsNormalized(): void
    {
        $id = $this->createItemWithGeometry('MULTIPOINT((0 0),(1 1))');

        $value = $this->connection->fetchOne(
            'SELECT `value` FROM `value` WHERE `resource_id` = :id AND `type` = "geometry"',
            ['id' => $id]
        );
        $this->assertSame('MULTIPOINT(0 0,1 1)', $value);

        $indexed = $this->connection->fetchOne(
            'SELECT ST_GeometryType(`value`) FROM `data_type_geometry` WHERE `resource_id` = :id',
            ['id' => $id]
        );
        $this->assertSame('MULTIPOINT', strtoupper((string) $indexed));
    }

    public function unsupportedGeometryProvider(): array
    {
        return [
            'geometry collection' => ['geometry', 'GEOMETRYCOLLECTION(POINT(0 0),LINESTRING(0 0,1 1))'],
            'geography collection' => ['geography', 'GEOMETRYCOLLECTION(POINT(2.29 48.85),POINT(2.35 48.86))'],
            'geography multipoint' => ['geography', 'MULTIPOINT(2.29 48.85,2.35 48.86)'],
            'geography multipolygon' => ['geography', 'MULTIPOLYGON(((2 48,3 48,3 49,2 48)))'],
        ];
    }

    /**
     * An unsupported geometry is a validation error, not a failure of the save.
     *
     * @dataProvider unsupportedGeometryProvider
     */
    public function testUnsupportedGeometryIsAValidationError(string $type, string $wkt): void
    {
        $pid = $this->getServiceLocator()->get('Common\EasyMeta')->propertyId('dcterms:spatial');
        $before = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `item`');
        try {
            $this->api()->create('items', ['dcterms:spatial' => [[
                'type' => $type, 'property_id' => $pid, '@value' => $wkt,
            ]]]);
            $this->fail('A validation exception is expected.');
        } catch (\Omeka\Api\Exception\ValidationException $e) {
            $this->assertArrayHasKey('dcterms:spatial', $e->getErrorStore()->getErrors());
        }
        $this->assertSame($before, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `item`'));

        // The entity manager stays usable for the next save. After a clear,
        // the identity must be a managed user again.
        $em = $this->getServiceLocator()->get('Omeka\EntityManager');
        $em->clear();
        $auth = $this->getServiceLocator()->get('Omeka\AuthenticationService');
        $auth->getStorage()->write($em->find(\Omeka\Entity\User::class, $auth->getIdentity()->getId()));
        $id = $this->createItemWithGeometry('POLYGON((0 0,1 0,1 1,0 0))');
        $this->assertNotFalse($this->connection->fetchOne(
            'SELECT 1 FROM `data_type_geometry` WHERE `resource_id` = ?',
            [$id]
        ));
    }
}
