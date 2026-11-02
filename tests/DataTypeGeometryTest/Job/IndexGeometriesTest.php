<?php declare(strict_types=1);

namespace DataTypeGeometryTest\Job;

use CommonTest\AbstractHttpControllerTestCase;
use DataTypeGeometry\Job\IndexGeometries;
use DataTypeGeometryTest\DataTypeGeometryTestTrait;

/**
 * The job reindexes the geometries of resources and annotations.
 */
class IndexGeometriesTest extends AbstractHttpControllerTestCase
{
    use DataTypeGeometryTestTrait;

    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connection;

    protected array $createdResources = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $this->connection = $this->getServiceLocator()->get('Omeka\Connection');
    }

    public function tearDown(): void
    {
        foreach (array_reverse($this->createdResources) as [$resourceName, $id]) {
            try {
                $this->api()->delete($resourceName, $id);
            } catch (\Throwable $e) {
            }
        }
        parent::tearDown();
    }

    protected function runJob(string $processMode): void
    {
        $job = new \Omeka\Entity\Job();
        $job->setArgs(['process_mode' => $processMode]);
        (new IndexGeometries($job, $this->getServiceLocator()))->perform();
        $this->getServiceLocator()->get('Omeka\EntityManager')->clear();
        $this->loginAdmin();
    }

    protected function hasAnnotate(): bool
    {
        $module = $this->getServiceLocator()->get('Omeka\ModuleManager')->getModule('Annotate');
        return $module && $module->getState() === \Omeka\Module\Manager::STATE_ACTIVE;
    }

    /**
     * The deprecated spatial functions without prefix "ST_" were removed from
     * MySQL 8, but MariaDB keeps them, so check the sql of the module directly.
     */
    public function testNoDeprecatedSpatialFunction(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src'));
        $found = [];
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $content = file_get_contents($file->getPathname());
            if (preg_match_all('~(?<![\w>:])(GeomFromText|GeometryFromText|PointFromText|PolygonFromText|AsText|AsWKT)\s*\(~', $content, $matches)) {
                $found[] = basename($file->getPathname()) . ': ' . implode(', ', array_unique($matches[1]));
            }
        }
        $this->assertSame([], $found);
    }

    public function testCommonReindexesResources(): void
    {
        $pid = $this->getServiceLocator()->get('Common\EasyMeta')->propertyId('dcterms:spatial');
        $id = $this->api()->create('items', ['dcterms:spatial' => [[
            'type' => 'geometry', 'property_id' => $pid, '@value' => 'POLYGON((0 0,1 0,1 1,0 0))',
        ]]])->getContent()->id();
        $this->createdResources[] = ['items', $id];

        $this->connection->executeStatement('DELETE FROM `data_type_geometry` WHERE `resource_id` = ?', [$id]);
        $this->runJob('common');

        $this->assertSame(
            'POLYGON((0 0,1 0,1 1,0 0))',
            $this->connection->fetchOne('SELECT ST_AsText(`value`) FROM `data_type_geometry` WHERE `resource_id` = ?', [$id])
        );
    }

    public function reindexModeProvider(): array
    {
        return [
            'resources reindex' => ['resources reindex'],
            'common' => ['common'],
        ];
    }

    /**
     * Reindexing keeps the data types and indexes each one in its table.
     *
     * @dataProvider reindexModeProvider
     */
    public function testReindexKeepsEachDataTypeInItsTable(string $processMode): void
    {
        $pid = $this->getServiceLocator()->get('Common\EasyMeta')->propertyId('dcterms:spatial');
        $id = $this->api()->create('items', ['dcterms:spatial' => [
            ['type' => 'geography', 'property_id' => $pid, '@value' => 'POINT(2.29 48.85)'],
            ['type' => 'geometry', 'property_id' => $pid, '@value' => 'POLYGON((0 0,1 0,1 1,0 0))'],
        ]])->getContent()->id();
        $this->createdResources[] = ['items', $id];

        $this->connection->executeStatement('DELETE FROM `data_type_geometry` WHERE `resource_id` = ?', [$id]);
        $this->connection->executeStatement('DELETE FROM `data_type_geography` WHERE `resource_id` = ?', [$id]);
        $this->runJob($processMode);

        $this->assertSame(
            ['geography', 'geometry'],
            $this->connection->fetchFirstColumn('SELECT `type` FROM `value` WHERE `resource_id` = ? AND `property_id` = ? ORDER BY `id`', [$id, $pid])
        );
        $this->assertSame(
            'POINT(2.29 48.85)',
            $this->connection->fetchOne('SELECT ST_AsText(`value`) FROM `data_type_geography` WHERE `resource_id` = ?', [$id])
        );
        $this->assertSame(
            ['POLYGON((0 0,1 0,1 1,0 0))'],
            $this->connection->fetchFirstColumn('SELECT ST_AsText(`value`) FROM `data_type_geometry` WHERE `resource_id` = ?', [$id])
        );
    }

    /**
     * The geometric values of the value annotations are reindexed too.
     */
    public function testValueAnnotationsAreReindexed(): void
    {
        $easyMeta = $this->getServiceLocator()->get('Common\EasyMeta');
        $titleId = $easyMeta->propertyId('dcterms:title');
        $spatialId = $easyMeta->propertyId('dcterms:spatial');
        $id = $this->api()->create('items', ['dcterms:title' => [[
            'type' => 'literal',
            'property_id' => $titleId,
            '@value' => 'Annotated title',
            '@annotation' => ['dcterms:spatial' => [[
                'type' => 'geography',
                'property_id' => $spatialId,
                '@value' => 'POINT(2.29 48.85)',
            ]]],
        ]]])->getContent()->id();
        $this->createdResources[] = ['items', $id];

        $valueAnnotationId = (int) $this->connection->fetchOne(
            'SELECT `value_annotation_id` FROM `value` WHERE `resource_id` = ? AND `value_annotation_id` IS NOT NULL',
            [$id]
        );
        $this->assertNotSame(0, $valueAnnotationId);

        $this->connection->executeStatement('DELETE FROM `data_type_geography` WHERE `resource_id` = ?', [$valueAnnotationId]);
        $this->runJob('resources reindex');

        $this->assertSame(
            'POINT(2.29 48.85)',
            $this->connection->fetchOne('SELECT ST_AsText(`value`) FROM `data_type_geography` WHERE `resource_id` = ?', [$valueAnnotationId])
        );
    }

    /**
     * A malformed value is skipped, but the other values are indexed.
     */
    public function testMalformedValueDoesNotPreventReindex(): void
    {
        $pid = $this->getServiceLocator()->get('Common\EasyMeta')->propertyId('dcterms:spatial');
        $id = $this->api()->create('items', ['dcterms:spatial' => [
            ['type' => 'geography', 'property_id' => $pid, '@value' => 'POINT(2.29 48.85)'],
        ]])->getContent()->id();
        $this->createdResources[] = ['items', $id];
        // A malformed value cannot be saved via the api.
        $this->connection->insert('`value`', [
            'resource_id' => $id,
            'property_id' => $pid,
            'type' => 'geography',
            '`value`' => 'POINT(2,29 48,85)',
            'is_public' => 1,
        ]);

        $this->connection->executeStatement('DELETE FROM `data_type_geography` WHERE `resource_id` = ?', [$id]);
        $this->runJob('common');

        $this->assertSame(
            ['POINT(2.29 48.85)'],
            $this->connection->fetchFirstColumn('SELECT ST_AsText(`value`) FROM `data_type_geography` WHERE `resource_id` = ?', [$id])
        );
    }

    /**
     * Create an annotation with a wkt target, with a media as selector or not.
     */
    protected function createCartographyAnnotation(string $wkt, ?\Omeka\Entity\Media $media, ?\Omeka\Entity\Item $source = null): int
    {
        $services = $this->getServiceLocator();
        $em = $services->get('Omeka\EntityManager');
        $easyMeta = $services->get('Common\EasyMeta');
        $property = fn (string $term) => $em->find(\Omeka\Entity\Property::class, $easyMeta->propertyId($term));

        $annotation = new \Annotate\Entity\Annotation();
        $annotation->setIsPublic(true);
        $annotation->setCreated(new \DateTime('now'));
        $em->persist($annotation);

        // The type is set by the job according to the selector.
        $wktValue = new \Omeka\Entity\Value();
        $wktValue->setResource($annotation);
        $wktValue->setProperty($property('rdf:value'));
        $wktValue->setType('geometry');
        $wktValue->setValue($wkt);
        $wktValue->setIsPublic(true);
        $em->persist($wktValue);
        $values = [$wktValue];

        if ($source) {
            $sourceValue = new \Omeka\Entity\Value();
            $sourceValue->setResource($annotation);
            $sourceValue->setProperty($property('oa:hasSource'));
            $sourceValue->setType('resource');
            $sourceValue->setValueResource($source);
            $sourceValue->setIsPublic(true);
            $em->persist($sourceValue);
            $values[] = $sourceValue;
        }

        if ($media) {
            $selector = new \Omeka\Entity\Value();
            $selector->setResource($annotation);
            $selector->setProperty($property('oa:hasSelector'));
            $selector->setType('resource');
            $selector->setValueResource($media);
            $selector->setIsPublic(true);
            $em->persist($selector);
            $values[] = $selector;
        }
        $em->flush();

        foreach ($values as $value) {
            $annotationValue = new \Annotate\Entity\AnnotationValue();
            $annotationValue->setAnnotation($annotation);
            $annotationValue->setValue($value);
            $annotationValue->setField('target');
            $annotationValue->setOrdinal(1);
            $em->persist($annotationValue);
        }
        $em->flush();

        $id = (int) $annotation->getId();
        $this->createdResources[] = ['annotations', $id];
        return $id;
    }

    protected function createMedia(): \Omeka\Entity\Media
    {
        $em = $this->getServiceLocator()->get('Omeka\EntityManager');
        $itemId = $this->api()->create('items', [])->getContent()->id();
        $this->createdResources[] = ['items', $itemId];
        $media = new \Omeka\Entity\Media();
        $media->setItem($em->find(\Omeka\Entity\Item::class, $itemId));
        $media->setIngester('html');
        $media->setRenderer('html');
        $media->setData(['html' => '<p>map</p>']);
        $media->setIsPublic(true);
        $media->setCreated(new \DateTime('now'));
        $em->persist($media);
        $em->flush();
        return $media;
    }

    /**
     * A target drawn on an image without selector gets the single media of its
     * source, but a target on a map is not modified.
     */
    public function testFixSelectorsOfTargetsDrawnOnImage(): void
    {
        if (!$this->hasAnnotate()) {
            $this->markTestSkipped('Requires module Annotate.');
        }

        $media = $this->createMedia();
        $item = $media->getItem();
        $onImage = $this->createCartographyAnnotation('POLYGON((100 200,300 200,300 400,100 200))', null, $item);
        $onMap = $this->createCartographyAnnotation('POINT(2.29 48.85)', null, $item);
        // Index the targets as old versions did, without selector.
        $this->runJob('cartography');

        $this->runJob('fix selectors');

        $selector = fn (int $id) => $this->connection->fetchOne(
            'SELECT `value_resource_id` FROM `value` WHERE `resource_id` = ? AND `property_id` = ?',
            [$id, $this->getServiceLocator()->get('Common\EasyMeta')->propertyId('oa:hasSelector')]
        );
        $this->assertSame((string) $media->getId(), (string) $selector($onImage));
        $this->assertFalse($selector($onMap));

        $type = fn (int $id) => $this->connection->fetchOne(
            'SELECT `type` FROM `value` WHERE `resource_id` = ? AND `type` IN ("geometry", "geography")',
            [$id]
        );
        $this->assertSame('geometry', $type($onImage));
        $this->assertSame('geography', $type($onMap));
        $this->assertNotFalse($this->connection->fetchOne('SELECT 1 FROM `data_type_geometry` WHERE `resource_id` = ?', [$onImage]));
    }

    public function annotationModeProvider(): array
    {
        return [
            'cartography' => ['cartography'],
            'common' => ['common'],
        ];
    }

    /**
     * @dataProvider annotationModeProvider
     */
    public function testAnnotationTargetsAreTypedAndIndexed(string $processMode): void
    {
        if (!$this->hasAnnotate()) {
            $this->markTestSkipped('Requires module Annotate.');
        }

        $media = $this->createMedia();
        $onMedia = $this->createCartographyAnnotation('POLYGON((0 0,10 0,10 10,0 0))', $media);
        $onMap = $this->createCartographyAnnotation('POINT(2.29 48.85)', null);

        $this->runJob($processMode);

        $type = fn (int $id) => $this->connection->fetchOne(
            'SELECT `type` FROM `value` WHERE `resource_id` = ? AND `type` IN ("geometry", "geography")',
            [$id]
        );
        $this->assertSame('geometry', $type($onMedia));
        $this->assertSame('geography', $type($onMap));

        $this->assertSame(
            'POLYGON((0 0,10 0,10 10,0 0))',
            $this->connection->fetchOne('SELECT ST_AsText(`value`) FROM `data_type_geometry` WHERE `resource_id` = ?', [$onMedia])
        );
        $this->assertFalse($this->connection->fetchOne('SELECT 1 FROM `data_type_geography` WHERE `resource_id` = ?', [$onMedia]));
        $this->assertNotFalse($this->connection->fetchOne('SELECT 1 FROM `data_type_geography` WHERE `resource_id` = ?', [$onMap]));
        $this->assertFalse($this->connection->fetchOne('SELECT 1 FROM `data_type_geometry` WHERE `resource_id` = ?', [$onMap]));
    }
}
