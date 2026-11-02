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

    protected $elementTabs = [
        'settings' => 'Settings', // @translate
        'jobs' => 'Jobs', // @translate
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

    public function setDatabaseVersion(DatabaseVersion $databaseVersion): self
    {
        $this->databaseVersion = $databaseVersion;
        return $this;
    }
}
