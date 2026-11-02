<?php declare(strict_types=1);

namespace DataTypeGeometry\Form;

use DataTypeGeometry\DataType\Geography;
use Common\Form\Element as CommonElement;
use DataTypeGeometry\View\Helper\DatabaseVersion;
use Laminas\Form\Element;
use Laminas\Form\Form;

class ConfigForm extends Form
{
    /**
     * @var \DataTypeGeometry\View\Helper\DatabaseVersion
     */
    protected $databaseVersion;

    /**
     * @var \Doctrine\DBAL\Connection
     */
    protected $connection;

    /**
     * @var \Laminas\I18n\Translator\TranslatorInterface
     */
    protected $translator;

    /**
     * @var \Laminas\View\Helper\Url
     */
    protected $urlHelper;

    protected $elementTabs = [
        'settings' => 'Settings', // @translate
        'jobs' => 'Jobs', // @translate
        'audit' => 'Audit', // @translate
    ];

    public function init(): void
    {
        $this
            ->setOption('element_tabs', $this->elementTabs)
            ->add([
                'name' => 'datatypegeometry_locate_srid',
                'type' => Element\Number::class,
                'options' => [
                    'tab' => 'settings',
                    'label' => 'Spatial reference id (Srid) for Locate', // @translate
                    'info' => <<<'TXT'
                        The Srid allows to take the curvature of the Earth into account for map.
                        Recommended: 3857 (OpenStreetMap and web maps) or 4326 (default, used by gps and expert tools).
                        It is displayed in the json-ld output.
                        TXT, // @translate
                ],
                'attributes' => [
                    'id' => 'datatypegeometry_locate_srid',
                    'min' => 0,
                    'max' => 99999,
                    'step' => 1,
                    'placeholder' => Geography::DEFAULT_SRID,
                ],
            ])
            ->add([
                'name' => 'datatypegeometry_support_geographic_search',
                'type' => Element\Checkbox::class,
                'options' => [
                    'tab' => 'settings',
                    'label' => 'Database support search on a geographic sphere', // @translate
                ],
                'attributes' => [
                    'id' => 'datatypegeometry_support_geographic_search',
                    'value' => $this->databaseVersion->supportGeographicSearch()
                        && $this->databaseVersion->isDatabaseRecent(),
                    'disabled' => !$this->databaseVersion->supportGeographicSearch()
                        || !$this->databaseVersion->isDatabaseRecent(),
                ],
            ]);

        $hasAnnotate = (bool) $this->getOption('is_annotate_active');
        $hasCartography = $hasAnnotate && $this->getOption('is_cartography_active');

        $this
            ->add([
                'name' => 'datatypegeometry_modules_note',
                'type' => CommonElement\Note::class,
                'options' => [
                    'tab' => 'jobs',
                    'text' => 'The tasks about annotations require the module Annotate and the tasks about annotation targets require the module Cartography.', // @translate
                ],
            ])
            ->add([
                'name' => 'datatypegeometry_batch_edit_note',
                'type' => CommonElement\Note::class,
                'options' => [
                    'tab' => 'jobs',
                    'text' => 'Use "Batch edit items" to convert coordinates to/from mapping markers (require module Mapping).', // @translate
                ],
            ])
            ->add([
                'name' => 'process_mode',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'tab' => 'jobs',
                    'label' => 'Process job', // @translate
                    'value_column' => true,
                    'value_options' => [
                        'check' => [
                            'label' => 'Check', // @translate
                            'options' => [
                                'check' => 'Check well-formedness of all geometric values', // @translate
                                'check geometry' => 'Check well-formedness of geometries', // @translate
                                'check geography' => 'Check well-formedness of geographies', // @translate
                                'fix linestring' => 'Replace bad linestrings by points', // @translate
                                [
                                    'value' => 'fix selectors',
                                    'label' => 'Add the image as selector to the annotation targets out of the bounds of a map, when the source has a single media', // @translate
                                    'disabled' => !$hasCartography,
                                ],
                            ],
                        ],
                        'reindex' => [
                            'label' => 'Reindex (values are not modified)', // @translate
                            'options' => [
                                'common' => 'Reindex all (resources, annotations and annotation targets)', // @translate
                                'resources reindex' => 'Reindex resources', // @translate
                                [
                                    'value' => 'annotations reindex',
                                    'label' => 'Reindex annotations', // @translate
                                    'disabled' => !$hasAnnotate,
                                ],
                                [
                                    'value' => 'cartography',
                                    'label' => 'Annotation targets (geometry if image, geography if map)', // @translate
                                    'disabled' => !$hasCartography,
                                ],
                            ],
                        ],
                        'convert' => [
                            'label' => 'Convert (all geometric values are modified)', // @translate
                            'options' => [
                                'resources geometry' => 'Set resources as geometry', // @translate
                                'resources geography' => 'Set resources as geography', // @translate
                                [
                                    'value' => 'annotations geometry',
                                    'label' => 'Set annotations as geometry', // @translate
                                    'disabled' => !$hasAnnotate,
                                ],
                                [
                                    'value' => 'annotations geography',
                                    'label' => 'Set annotations as geography', // @translate
                                    'disabled' => !$hasAnnotate,
                                ],
                            ],
                        ],
                        'maintenance' => [
                            'label' => 'Maintenance', // @translate
                            'options' => [
                                [
                                    'value' => 'truncate',
                                    'label' => 'Remove all indexes', // @translate
                                    'disabled' => true,
                                ],
                            ],
                        ],
                    ],
                ],
                'attributes' => [
                    'id' => 'process_mode',
                    'required' => false,
                    'style' => 'display: inline-block;',
                ],
            ]);

        $this
            ->add([
                'name' => 'process',
                'type' => Element\Submit::class,
                'options' => [
                    'tab' => 'jobs',
                    'label' => 'Run in background', // @translate
                ],
                'attributes' => [
                    'id' => 'process',
                    'value' => 'Process', // @translate
                ],
            ]);

        $this
            ->add([
                'name' => 'datatypegeometry_audit',
                'type' => CommonElement\Note::class,
                'options' => [
                    'tab' => 'audit',
                    'text' => $this->auditHtml(),
                    'disable_html_escape' => true,
                ],
            ]);

        $inputFilter = $this->getInputFilter();
        $inputFilter
            ->add([
                'name' => 'datatypegeometry_locate_srid',
                'required' => false,
            ])
            ->add([
                'name' => 'datatypegeometry_support_geographic_search',
                'required' => false,
            ])
            ->add([
                'name' => 'process_mode',
                'required' => false,
            ]);
    }

    /**
     * Compare the number of geometric values and of indexed values.
     *
     * The queries are quick, even on big bases, since they use only the index
     * of the data types and the tables of the indexes.
     */
    protected function auditHtml(): string
    {
        if (!$this->connection || !$this->translator) {
            return '';
        }

        $values = $this->connection
            ->executeQuery('SELECT `type`, COUNT(*) FROM `value` WHERE `type` IN ("geometry", "geography") GROUP BY `type`')
            ->fetchAllKeyValue();
        $indexes = [
            'geometry' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `data_type_geometry`'),
            'geography' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `data_type_geography`'),
        ];
        $labels = [
            'geometry' => $this->translator->translate('Geometries'), // @translate
            'geography' => $this->translator->translate('Geographies'), // @translate
        ];

        $escape = fn ($string) => htmlspecialchars((string) $string, ENT_QUOTES | ENT_HTML5);
        $rows = '';
        $isComplete = true;
        foreach ($indexes as $dataType => $indexed) {
            $total = (int) ($values[$dataType] ?? 0);
            $isComplete = $isComplete && $total === $indexed;
            $rows .= sprintf(
                '<tr><td>%1$s</td><td>%2$d</td><td>%3$d</td></tr>',
                $escape($labels[$dataType]), $total, $indexed
            );
        }

        $html = sprintf(
            '<table class="tablesaw"><thead><tr><th>%1$s</th><th>%2$s</th><th>%3$s</th></tr></thead><tbody>%4$s</tbody></table>',
            $escape($this->translator->translate('Data type')), // @translate
            $escape($this->translator->translate('Values')), // @translate
            $escape($this->translator->translate('Indexed values')), // @translate
            $rows
        );

        $message = $isComplete
            ? $this->translator->translate('All geometric values are indexed.') // @translate
            : $this->translator->translate('Some geometric values are not indexed, so they are not found by the geographic search. Run the job "Reindex all", then check the malformed values in its logs.'); // @translate

        $html .= sprintf('<p class="%1$s">%2$s</p>', $isComplete ? 'success' : 'warning', $escape($message));

        // List the resources with issues, so they can be checked one by one.
        $issues = [
            [
                'message' => 'Geometric values that are not indexed (for example a geometry in the body of an annotation): %d resources.', // @translate
                'sql' => <<<'SQL'
                    SELECT DISTINCT `v`.`resource_id`, `r`.`resource_type`
                    FROM `value` AS `v`
                    INNER JOIN `resource` AS `r` ON `r`.`id` = `v`.`resource_id`
                    WHERE (`v`.`type` = "geography" AND NOT EXISTS (
                            SELECT 1 FROM `data_type_geography` AS `g`
                            WHERE `g`.`resource_id` = `v`.`resource_id` AND `g`.`property_id` = `v`.`property_id`
                        ))
                        OR (`v`.`type` = "geometry" AND NOT EXISTS (
                            SELECT 1 FROM `data_type_geometry` AS `g`
                            WHERE `g`.`resource_id` = `v`.`resource_id` AND `g`.`property_id` = `v`.`property_id`
                        ))
                    ORDER BY `v`.`resource_id`
                    SQL,
            ],
            [
                // Some functions may not be supported on a geographic srid by
                // some databases.
                'message' => 'Geographies out of the bounds of longitudes and latitudes, so they cannot be found on a map (they may be coordinates of an image that should be geometries): %d resources.', // @translate
                'sql' => <<<'SQL'
                    SELECT DISTINCT `g`.`resource_id`, `r`.`resource_type`
                    FROM `data_type_geography` AS `g`
                    INNER JOIN `resource` AS `r` ON `r`.`id` = `g`.`resource_id`
                    WHERE ST_X(ST_Centroid(`g`.`value`)) NOT BETWEEN -180 AND 180
                        OR ST_Y(ST_Centroid(`g`.`value`)) NOT BETWEEN -90 AND 90
                    ORDER BY `g`.`resource_id`
                    SQL,
            ],
        ];
        $hasSource = $this->connection->executeQuery('SHOW TABLES LIKE "annotation_value"')->fetchOne()
            ? (int) $this->connection->fetchOne(
                'SELECT `property`.`id` FROM `property` INNER JOIN `vocabulary` ON `vocabulary`.`id` = `property`.`vocabulary_id` WHERE `vocabulary`.`prefix` = "oa" AND `property`.`local_name` = "hasSource"'
            )
            : 0;
        if ($hasSource) {
            // The property "oa:hasSource" is used only in the targets, so the
            // part of the source is not checked, that is quicker.
            $issues[] = [
                'message' => 'Annotations with a geometric target without source, so they cannot be displayed nor fixed: %d annotations.', // @translate
                'sql' => <<<SQL
                    SELECT DISTINCT `v`.`resource_id`, "Annotate\\\\Entity\\\\Annotation" AS `resource_type`
                    FROM `value` AS `v`
                    INNER JOIN `annotation_value` AS `av` ON `av`.`id` = `v`.`id` AND `av`.`field` = "target"
                    WHERE `v`.`type` IN ("geometry", "geography")
                        AND NOT EXISTS (
                            SELECT 1
                            FROM `value` AS `s`
                            WHERE `s`.`resource_id` = `v`.`resource_id`
                                AND `s`.`property_id` = $hasSource
                        )
                    ORDER BY `v`.`resource_id`
                    SQL,
            ];
        }

        foreach ($issues as $issue) {
            try {
                $rows = $this->connection->executeQuery($issue['sql'])->fetchAllKeyValue();
            } catch (\Throwable $e) {
                continue;
            }
            if (!$rows) {
                continue;
            }
            $html .= sprintf(
                '<p class="warning">%s</p>',
                $escape(sprintf($this->translator->translate($issue['message']), count($rows)))
            );
            // One link by resource type to the browse page, by chunks to keep
            // a short url.
            $byType = [];
            foreach ($rows as $id => $resourceType) {
                $byType[$resourceType][] = (int) $id;
            }
            // A value annotation has no admin page, so use the resource of the
            // annotated value.
            if (!empty($byType['Omeka\\Entity\\ValueAnnotation'])) {
                $owners = $this->connection->executeQuery(
                    'SELECT DISTINCT `v`.`resource_id`, `r`.`resource_type` FROM `value` AS `v` INNER JOIN `resource` AS `r` ON `r`.`id` = `v`.`resource_id` WHERE `v`.`value_annotation_id` IN (:ids)',
                    ['ids' => $byType['Omeka\\Entity\\ValueAnnotation']],
                    ['ids' => \Doctrine\DBAL\Connection::PARAM_INT_ARRAY]
                )->fetchAllKeyValue();
                unset($byType['Omeka\\Entity\\ValueAnnotation']);
                foreach ($owners as $id => $resourceType) {
                    $byType[$resourceType][] = (int) $id;
                }
                $byType = array_map(fn ($ids) => array_values(array_unique($ids)), $byType);
            }
            $links = [];
            foreach ($byType as $resourceType => $ids) {
                foreach (array_chunk($ids, 500) as $chunk) {
                    $label = sprintf('%1$s (%2$d)', $this->resourceTypeLabel((string) $resourceType), count($chunk));
                    $url = $this->resourceBrowseUrl((string) $resourceType, $chunk);
                    $links[] = $url
                        ? sprintf('<a href="%1$s" target="_blank" rel="noopener">%2$s</a>', $escape($url), $escape($label))
                        : $escape($label . ': ' . implode(',', $chunk));
                }
            }
            $html .= '<p>' . implode(' · ', $links) . '</p>';
        }

        return $html;
    }

    protected function resourceTypeLabel(string $resourceType): string
    {
        $labels = [
            'Omeka\\Entity\\Item' => 'Items', // @translate
            'Omeka\\Entity\\ItemSet' => 'Item sets', // @translate
            'Omeka\\Entity\\Media' => 'Media', // @translate
            'Annotate\\Entity\\Annotation' => 'Annotations', // @translate
        ];
        return isset($labels[$resourceType])
            ? $this->translator->translate($labels[$resourceType])
            : $resourceType;
    }

    /**
     * Get the admin url to browse a list of resources, if available.
     */
    protected function resourceBrowseUrl(string $resourceType, array $ids): ?string
    {
        if (!$this->urlHelper) {
            return null;
        }
        $controllers = [
            'Omeka\\Entity\\Item' => 'item',
            'Omeka\\Entity\\ItemSet' => 'item-set',
            'Omeka\\Entity\\Media' => 'media',
        ];
        $options = ['query' => ['id' => implode(',', $ids)]];
        try {
            if ($resourceType === 'Annotate\\Entity\\Annotation') {
                return $this->urlHelper->__invoke('admin/annotate', [], $options);
            }
            return isset($controllers[$resourceType])
                ? $this->urlHelper->__invoke('admin/default', ['controller' => $controllers[$resourceType], 'action' => 'browse'], $options)
                : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function setUrlHelper(\Laminas\View\Helper\Url $urlHelper): self
    {
        $this->urlHelper = $urlHelper;
        return $this;
    }

    public function setConnection(\Doctrine\DBAL\Connection $connection): self
    {
        $this->connection = $connection;
        return $this;
    }

    public function setTranslator(\Laminas\I18n\Translator\TranslatorInterface $translator): self
    {
        $this->translator = $translator;
        return $this;
    }

    public function setDatabaseVersion(DatabaseVersion $databaseVersion): self
    {
        $this->databaseVersion = $databaseVersion;
        return $this;
    }
}
