<?php declare(strict_types=1);

namespace DataTypeGeometry\Job;

use Omeka\Job\AbstractJob;

class IndexGeometries extends AbstractJob
{
    /**
     * @var \Omeka\Mvc\Controller\Plugin\Logger $logger
     */
    protected $logger;

    /**
     * @var \Doctrine\DBAL\Connection $connection
     */
    protected $connection;

    public function perform(): void
    {
        $services = $this->getServiceLocator();
        $this->logger = $services->get('Omeka\Logger');
        $referenceIdProcessor = new \Laminas\Log\Processor\ReferenceId();
        $referenceIdProcessor->setReferenceId('data-type-geometry/index-geometries/job_' . $this->job->getId());
        $this->logger->addProcessor($referenceIdProcessor);
        $this->connection = $services->get('Omeka\Connection');

        $processMode = $this->getArg('process_mode');
        $processModes = [
            'common',
            'resources reindex',
            'resources geometry',
            'resources geography',
            'annotations reindex',
            'annotations geometry',
            'annotations geography',
            'cartography',
            'check',
            'check geometry',
            'check geography',
            'fix linestring',
            'fix selectors',
            'truncate',
        ];
        if (!in_array($processMode, $processModes)) {
            $this->logger->info(
                'Indexing geometries stopped: no mode selected.' // @translate
            );
            return;
        }

        $needAnnotate = strpos($processMode, 'annotations') === 0
            || in_array($processMode, ['cartography', 'fix selectors']);
        if ($needAnnotate && !$this->hasAnnotate()) {
            $this->logger->err(
                'The task "{task}" requires the module Annotate.', // @translate
                ['task' => $processMode]
            );
            return;
        }

        switch ($processMode) {
            case 'resources reindex':
            case 'resources geometry':
            case 'resources geography':
            case 'annotations reindex':
            case 'annotations geometry':
            case 'annotations geography':
                $updateValues = strpos($processMode, 'reindex') === false;
                $isAnnotation = strpos($processMode, 'annotations') !== false;
                $isGeography = strpos($processMode, 'geography') !== false;
                $this->checkBefore(['isGeography' => null]);
                $this->reindex([
                    'updateValues' => $updateValues,
                    'isAnnotation' => $isAnnotation,
                    'isGeography' => $isGeography,
                ]);
                break;
            case 'cartography':
                $this->checkBefore(['isGeography' => null]);
                $this->indexCartographyTargets();
                break;
            case 'check':
                $this->check([
                    'isGeography' => null,
                ]);
                break;
            case 'check geometry':
            case 'check geography':
                $isGeography = strpos($processMode, 'geography') !== false;
                $this->check([
                    'isGeography' => $isGeography,
                ]);
                break;
            case 'fix linestring':
                $this->fix(['fix' => ['linestring']]);
                break;
            case 'fix selectors':
                $this->fixSelectors();
                $this->indexCartographyTargets();
                break;
            case 'truncate':
                $this->truncate();
                break;
            case 'common':
                // Reindex all without modification of the values.
                $this->checkBefore(['isGeography' => null]);
                $this->reindex([
                    'updateValues' => false,
                    'isAnnotation' => false,
                    'isGeography' => false,
                ]);
                if ($this->hasAnnotate()) {
                    $this->reindex([
                        'updateValues' => false,
                        'isAnnotation' => true,
                        'isGeography' => false,
                    ]);
                    $this->indexCartographyTargets();
                }
                break;
        }
    }

    /**
     * Check if the module Annotate is available (table of annotation parts).
     */
    protected function hasAnnotate(): bool
    {
        return (bool) $this->connection
            ->executeQuery('SHOW TABLES LIKE "annotation_value"')
            ->fetchOne();
    }

    protected function truncate(): void
    {
        $this->connection->executeStatement('SET foreign_key_checks = 0');
        $this->connection->executeStatement('TRUNCATE TABLE `data_type_geography`');
        $this->connection->executeStatement('TRUNCATE TABLE `data_type_geometry`');
        $this->connection->executeStatement('SET foreign_key_checks = 1');
        $this->logger->info(
            'Tables "data_type_geometry" and "data_type_geography" were truncated.' // @translate
        );
    }

    protected function reindex(array $options): void
    {
        $logger = $this->logger;
        $connection = $this->connection;

        $updateValues = $options['updateValues'];
        $isAnnotation = $options['isAnnotation'];
        $isGeography = $options['isGeography'];

        $resourceType = $isAnnotation
            ? 'annotations'
            : 'resources';
        $resourceTypes = $isAnnotation
            ? '"Annotate\\\\Entity\\\\Annotation", "Annotate\\\\Entity\\\\AnnotationBody", "Annotate\\\\Entity\\\\AnnotationTarget"'
            : '"Omeka\\\\Entity\\\\Item", "Omeka\\\\Entity\\\\ItemSet", "Omeka\\\\Entity\\\\Media", "Omeka\\\\Entity\\\\ValueAnnotation", "DigitalObject\\\\Entity\\\\DigitalObject"';
        $dataType = $isGeography
            ? 'geography'
            : 'geometry';
        $table = $isGeography
            ? 'data_type_geography'
            : 'data_type_geometry';
        $defaultSrid = (int) $this->getServiceLocator()->get('Omeka\Settings')
            ->get('datatypegeometry_locate_srid', 4326);
        $malformed = $this->sqlMalformedWkt('`value`.`value`');

        if ($updateValues) {
            $sql = <<<SQL
                UPDATE `value`
                INNER JOIN `resource` ON `resource`.`id` = `value`.`resource_id`
                SET `type` = "$dataType", `lang` = NULL, `value_resource_id` = NULL, `uri` = NULL
                WHERE `resource`.`resource_type` IN ($resourceTypes)
                AND `value`.`type` IN ("geometry", "geography");
                SQL;
            $connection->executeStatement($sql);
            $logger->info(
                'All geometric values for {resource_type} have now the data type "{data_type}".', // @translate
                ['resource_type' => $resourceType, 'data_type' => $dataType]
            );
        }

        $tables = [
            // 'geography:coordinates' => 'data_type_geography' ,
            // 'geometry:coordinates' => 'data_type_geometry' ,
            // 'geometry:position' => 'data_type_geometry' ,
            'geography' => 'data_type_geography' ,
            'geometry' => 'data_type_geometry' ,
        ];

        // Remove existing index for resources or annotations in all tables.
        foreach ($tables as $dataType => $table) {
            $srid = $table === 'data_type_geography' ? $defaultSrid : 0;

            $sql = <<<SQL
                DELETE FROM `$table`
                WHERE EXISTS (
                    SELECT 1
                    FROM `resource`
                    WHERE `resource`.`id` = `$table`.`resource_id`
                    AND `resource`.`resource_type` IN ($resourceTypes)
                );
                SQL;
            $connection->executeStatement($sql);
        }

        // Each data type is indexed in its table. When the values were updated,
        // they all have the same data type, so they are all in its table.
        foreach ($tables as $dataType => $table) {
            $dataTypes = '"' . $dataType . '"';

            // Insert without srid like a standard save, so the axis order of a
            // geographic srid is never applied to the wkt (MySQL 8).
            $sql = <<<SQL
                INSERT INTO `$table` (`resource_id`, `property_id`, `value`)
                SELECT `resource_id`, `property_id`, ST_GeomFromText(`value`)
                FROM `value`
                INNER JOIN `resource` ON `resource`.`id` = `value`.`resource_id`
                WHERE `resource`.`resource_type` IN ($resourceTypes)
                AND `value`.`type` IN ($dataTypes)
                AND `value`.`value` NOT LIKE "SRID%"
                AND NOT {$malformed}
                ORDER BY `value`.`id` ASC;
                SQL;
            $connection->executeStatement($sql);
            $sql = <<<SQL
                INSERT INTO `$table` (`resource_id`, `property_id`, `value`)
                SELECT `resource_id`, `property_id`, ST_GeomFromText(TRIM(SUBSTRING_INDEX(`value`, ';', -1)))
                FROM `value`
                INNER JOIN `resource` ON `resource`.`id` = `value`.`resource_id`
                WHERE `resource`.`resource_type` IN ($resourceTypes)
                AND `value`.`type` IN ($dataTypes)
                AND `value`.`value` LIKE "SRID%"
                AND NOT {$malformed}
                ORDER BY `value`.`id` ASC;
                SQL;
            $connection->executeStatement($sql);
        }

        $this->fixGeographySrid($defaultSrid);

        $logger->info(
            'Geometries were indexed.' // @translate
        );
    }

    protected function indexCartographyTargets(): void
    {
        $logger = $this->logger;
        $connection = $this->connection;

        // All annotation targets that have wkt and a media as selector are
        // "geometry", and other wkt targets are "geography".

        $easyMeta = $this->getServiceLocator()->get('Common\EasyMeta');

        $rdfValue = $easyMeta->propertyId('rdf:value');
        if (!$rdfValue) {
            $this->logger->err(
                'The property "rdf:value" was not found. Reinstall vocabulary "rdf".' // @translate
            );
            return;
        }

        $oaHasSelector = $easyMeta->propertyId('oa:hasSelector');
        if (!$oaHasSelector) {
            $this->logger->err(
                'The property "oa:hasSelector" was not found. Reinstall vocabulary "OpenAnnotation".' // @translate
            );
            return;
        }

        $defaultSrid = (int) $this->getServiceLocator()->get('Omeka\Settings')
            ->get('datatypegeometry_locate_srid', 4326);
        $malformed = $this->sqlMalformedWkt('`value`.`value`');

        // Since Annotate 3.4.12, the values of a target are values of the
        // annotation, listed with the field "target" in table annotation_value.

        // Set all targets wkt a geography (only for property "rdf:value").
        $sql = <<<SQL
            UPDATE `value`
            INNER JOIN `annotation_value` ON `annotation_value`.`id` = `value`.`id`
                AND `annotation_value`.`field` = "target"
            SET `value`.`type` = "geography", `value`.`lang` = NULL, `value`.`value_resource_id` = NULL, `value`.`uri` = NULL
            WHERE `value`.`type` IN ("geometry", "geography")
            AND `value`.`property_id` = $rdfValue;
            SQL;
        $connection->executeStatement($sql);

        // Set all media targets (via oa:hasSelector) wkt a geometry (only for
        // "rdf:value"). The selector is a value of the same target part. The
        // double sub-query avoids the error 1093 of MySQL.
        $sql = <<<SQL
            UPDATE `value`
            SET `value`.`type` = "geometry", `value`.`lang` = NULL, `value`.`value_resource_id` = NULL, `value`.`uri` = NULL
            WHERE `value`.`type` IN ("geometry", "geography")
            AND `value`.`property_id` = $rdfValue
            AND `value`.`id` IN (
            SELECT `id` FROM (
                SELECT DISTINCT `target`.`id`
                FROM `annotation_value` AS `target`
                INNER JOIN `annotation_value` AS `part`
                    ON `part`.`annotation_id` = `target`.`annotation_id`
                    AND `part`.`ordinal` = `target`.`ordinal`
                    AND `part`.`field` = "target"
                INNER JOIN `value` AS `selector` ON `selector`.`id` = `part`.`id`
                    AND `selector`.`property_id` = $oaHasSelector
                INNER JOIN `resource` ON `resource`.`id` = `selector`.`value_resource_id`
                    AND `resource`.`resource_type` IN ("Omeka\\\\Entity\\\\Media", "DigitalObject\\\\Entity\\\\DigitalObject")
                WHERE `target`.`field` = "target"
            ) AS `w`
            );
            SQL;
        $connection->executeStatement($sql);
        $logger->info(
            'All geometric values for cartographic annotation targets were updated according to their type (describe or locate).' // @translate
        );

        $tables = [
            'geography' => 'data_type_geography' ,
            'geometry' => 'data_type_geometry' ,
        ];
        foreach ($tables as $dataType => $table) {
            // Remove existing index for annotation targets only.
            $sql = <<<SQL
                DELETE FROM `$table`
                WHERE `$table`.`property_id` = $rdfValue
                AND EXISTS (
                    SELECT 1
                    FROM `resource`
                    WHERE `resource`.`id` = `$table`.`resource_id`
                    AND `resource`.`resource_type` = "Annotate\\\\Entity\\\\Annotation"
                );
                SQL;
            $connection->executeStatement($sql);

            // Index annotation targets without srid like a standard save.
            $sql = <<<SQL
                INSERT INTO `$table` (`resource_id`, `property_id`, `value`)
                SELECT `value`.`resource_id`, `value`.`property_id`, ST_GeomFromText(`value`.`value`)
                FROM `value`
                INNER JOIN `annotation_value` ON `annotation_value`.`id` = `value`.`id`
                    AND `annotation_value`.`field` = "target"
                WHERE `value`.`type` = "$dataType"
                AND `value`.`property_id` = $rdfValue
                AND `value`.`value` NOT LIKE "SRID%"
                AND NOT {$malformed}
                ORDER BY `value`.`id` ASC;
                SQL;
            $connection->executeStatement($sql);
            $sql = <<<SQL
                INSERT INTO `$table` (`resource_id`, `property_id`, `value`)
                SELECT `value`.`resource_id`, `value`.`property_id`, ST_GeomFromText(TRIM(SUBSTRING_INDEX(`value`.`value`, ';', -1)))
                FROM `value`
                INNER JOIN `annotation_value` ON `annotation_value`.`id` = `value`.`id`
                    AND `annotation_value`.`field` = "target"
                WHERE `value`.`type` = "$dataType"
                AND `value`.`property_id` = $rdfValue
                AND `value`.`value` LIKE "SRID%"
                AND NOT {$malformed}
                ORDER BY `value`.`id` ASC;
                SQL;
            $connection->executeStatement($sql);
        }

        $this->fixGeographySrid($defaultSrid);

        $logger->info(
            'Geometries were indexed for annotation targets.' // @translate
        );
    }

    /**
     * Set the srid of the geographies, like the module after a standard save.
     *
     * The update is not supported by MariaDB, where the srid stays 0, like for
     * a standard save.
     *
     * @see \DataTypeGeometry\Module::fixSridInDatabase()
     */
    protected function fixGeographySrid(int $srid): void
    {
        $sql = <<<SQL
            UPDATE `data_type_geography`
            SET `value` = ST_SRID(`value`, $srid)
            WHERE ST_SRID(`value`) != $srid;
            SQL;
        try {
            $this->connection->executeStatement($sql);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Check before a process: the values with issues are not indexed.
     */
    protected function checkBefore(array $options): void
    {
        if (!$this->check($options)) {
            $this->logger->warn(
                'The values with issues are not indexed. Fix them, then reindex.' // @translate
            );
        }
    }

    /**
     * Get the sql condition of a malformed wkt, that cannot be indexed.
     */
    protected function sqlMalformedWkt(string $column): string
    {
        return <<<SQL
            ($column LIKE "POINT%,%"
                OR ($column LIKE "LINESTRING%" AND $column NOT LIKE "%,%")
                OR ($column LIKE "POLYGON%" AND $column NOT LIKE "%,%,%,%"))
            SQL;
    }

    /**
     * Check if geo values are well-formed.
     */
    protected function check(array $options): bool
    {
        $logger = $this->logger;
        $connection = $this->connection;

        $isGeography = $options['isGeography'] ?? null;
        if ($isGeography === null) {
            $dataTypes = [
                'geography',
                'geometry',
            ];
        } else {
            $dataTypes = $isGeography
                ? ['geography']
                : ['geometry'];
        }

        $success = true;
        $malformed = $this->sqlMalformedWkt('value.value');

        foreach ($dataTypes as $dataType) {
            $sql = <<<SQL
                SELECT COUNT(value.id)
                FROM value
                INNER JOIN resource ON resource.id = value.resource_id
                WHERE value.type = "$dataType"
                AND {$malformed}
                ORDER BY value.id ASC;
                SQL;

            $total = $connection->executeQuery($sql)->fetchOne();

            if (!$total) {
                $logger->notice(
                    'There seems no issues in {data_type}.', // @translate
                    ['data_type' => in_array($dataType, ['geography', 'geography:coordinates']) ? 'geographies' : 'geometries']
                );
                continue;
            }

            $success = false;

            $sql = <<<SQL
                SELECT
                    value.id AS "value id",
                    resource.resource_type as "resource type",
                    value.resource_id as "resource id",
                    CASE
                        WHEN value.value LIKE "POINT%,%" THEN "Bad point"
                        WHEN (value.value LIKE "LINESTRING%" AND value.value NOT LIKE "%,%") THEN "Line requires at least two points"
                        WHEN (value.value LIKE "POLYGON%" AND value.value NOT LIKE "%,%,%,%") THEN "Polygon requires at least four points"
                    END AS "issue",
                    value.value AS "value"
                FROM value
                INNER JOIN resource ON resource.id = value.resource_id
                WHERE value.type = "$dataType"
                AND {$malformed}
                ORDER BY value.id ASC;
                SQL;

            $logger->warn(
                'These {count} {data_type} have issues.', // @translate
                ['count' => $total, 'data_type' => in_array($dataType, ['geography', 'geography:coordinates']) ? 'geographies' : 'geometries']
            );

            $stmt = $connection->executeQuery($sql);
            while ($row = $stmt->fetchAssociative()) {
                $logger->warn(
                    json_encode($row)
                );
            }
        }

        return $success;
    }

    protected function fix(array $options): void
    {
        $logger = $this->logger;
        $connection = $this->connection;

        $fixes = $options['fix'];
        foreach ($fixes as $fix) {
            switch ($fix) {
                case 'linestring':
                    $sql = <<<SQL
                        UPDATE value
                        INNER JOIN resource ON resource.id = value.resource_id
                        SET value = REPLACE(value, "LINESTRING", "POINT")
                        WHERE
                            value.value LIKE "LINESTRING%" AND value.value NOT LIKE "%,%"
                        SQL;

                    $total = $connection->executeStatement($sql);
                    if ($total) {
                        $logger->notice(
                            '{count} bad "linestring()" were replaced by "point()".', // @translate
                            ['count' => $total]
                        );
                    } else {
                        $logger->notice(
                            'No bad "linestring()" found.' // @translate
                        );
                    }
                    break;
            }
        }
    }

    /**
     * Add the missing selector of the annotation targets drawn on an image.
     *
     * Old versions of the module Cartography saved some targets drawn on an
     * image without the media as selector, so they were typed as geographies,
     * although their coordinates are pixels. Only the targets out of the
     * bounds of longitudes and latitudes are fixed, when the source item has a
     * single media, since a target on a map has no selector too.
     */
    protected function fixSelectors(): void
    {
        $easyMeta = $this->getServiceLocator()->get('Common\EasyMeta');
        $rdfValue = $easyMeta->propertyId('rdf:value');
        $oaHasSource = $easyMeta->propertyId('oa:hasSource');
        $oaHasSelector = $easyMeta->propertyId('oa:hasSelector');
        if (!$rdfValue || !$oaHasSource || !$oaHasSelector) {
            $this->logger->err(
                'The properties "rdf:value", "oa:hasSource" and "oa:hasSelector" are required.' // @translate
            );
            return;
        }

        // The bounds are checked on the indexes, where the wkt is already
        // parsed, so a malformed value cannot break the query.
        $outOfBounds = function (string $table) use ($rdfValue): string {
            return <<<SQL
                EXISTS (
                    SELECT 1
                    FROM `$table` AS `geo`
                    WHERE `geo`.`resource_id` = `value`.`resource_id`
                        AND `geo`.`property_id` = $rdfValue
                        AND (ST_X(ST_Centroid(`geo`.`value`)) NOT BETWEEN -180 AND 180
                            OR ST_Y(ST_Centroid(`geo`.`value`)) NOT BETWEEN -90 AND 90)
                )
                SQL;
        };
        $sql = <<<SQL
            SELECT `value`.`id`, `value`.`resource_id`, `value`.`is_public`, `target`.`ordinal`,
                (
                    SELECT `source`.`value_resource_id`
                    FROM `value` AS `source`
                    INNER JOIN `annotation_value` AS `source_part`
                        ON `source_part`.`id` = `source`.`id`
                        AND `source_part`.`field` = "target"
                        AND `source_part`.`ordinal` = `target`.`ordinal`
                    WHERE `source`.`resource_id` = `value`.`resource_id`
                        AND `source`.`property_id` = $oaHasSource
                    LIMIT 1
                ) AS `item_id`
            FROM `value`
            INNER JOIN `annotation_value` AS `target`
                ON `target`.`id` = `value`.`id`
                AND `target`.`field` = "target"
            WHERE `value`.`property_id` = $rdfValue
                AND `value`.`type` IN ("geometry", "geography")
                AND ({$outOfBounds('data_type_geography')} OR {$outOfBounds('data_type_geometry')})
                AND NOT EXISTS (
                    SELECT 1
                    FROM `value` AS `selector`
                    INNER JOIN `annotation_value` AS `selector_part`
                        ON `selector_part`.`id` = `selector`.`id`
                        AND `selector_part`.`field` = "target"
                        AND `selector_part`.`ordinal` = `target`.`ordinal`
                    WHERE `selector`.`resource_id` = `value`.`resource_id`
                        AND `selector`.`property_id` = $oaHasSelector
                )
            ORDER BY `value`.`id`
            SQL;
        $targets = $this->connection->executeQuery($sql)->fetchAllAssociative();
        if (!$targets) {
            $this->logger->notice(
                'No annotation target without selector found.' // @translate
            );
            return;
        }

        // Get the media of the source items that have a single media.
        $itemIds = array_values(array_unique(array_filter(array_map('intval', array_column($targets, 'item_id')))));
        $singleMedia = $itemIds
            ? $this->connection->executeQuery(
                'SELECT `item_id`, MIN(`id`) FROM `media` WHERE `item_id` IN (:ids) GROUP BY `item_id` HAVING COUNT(*) = 1',
                ['ids' => $itemIds],
                ['ids' => \Doctrine\DBAL\Connection::PARAM_INT_ARRAY]
            )->fetchAllKeyValue()
            : [];

        $fixed = [];
        $notFixed = [];
        $this->connection->beginTransaction();
        try {
            foreach ($targets as $target) {
                $mediaId = $singleMedia[(int) $target['item_id']] ?? null;
                if (!$mediaId) {
                    $notFixed[] = (int) $target['resource_id'];
                    continue;
                }
                $this->connection->insert('`value`', [
                    'resource_id' => (int) $target['resource_id'],
                    'property_id' => $oaHasSelector,
                    'type' => 'resource',
                    'value_resource_id' => (int) $mediaId,
                    'is_public' => (int) $target['is_public'],
                ]);
                $this->connection->insert('`annotation_value`', [
                    'id' => (int) $this->connection->lastInsertId(),
                    'annotation_id' => (int) $target['resource_id'],
                    'field' => 'target',
                    'ordinal' => (int) $target['ordinal'],
                ]);
                $fixed[] = (int) $target['resource_id'];
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }

        $this->logger->notice(
            'The media was added as selector to {count} annotation targets drawn on an image: {ids}.', // @translate
            ['count' => count($fixed), 'ids' => implode(', ', $fixed)]
        );
        if ($notFixed) {
            $this->logger->warn(
                'These {count} annotations cannot be fixed automatically, since their source has no media or several ones: {ids}.', // @translate
                ['count' => count($notFixed), 'ids' => implode(', ', array_unique($notFixed))]
            );
        }
    }
}
