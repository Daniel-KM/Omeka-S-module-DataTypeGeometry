<?php declare(strict_types=1);

namespace DataTypeGeometry\DataType;

use CrEOF\Geo\WKT\Parser as GeoWktParser;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Adapter\AbstractEntityAdapter;
use Omeka\Api\Representation\ValueRepresentation;
use Omeka\DataType\AbstractDataType as BaseAbstractDataType;
use Omeka\DataType\ValueAnnotatingInterface;
use Omeka\Entity\Value;

abstract class AbstractDataType extends BaseAbstractDataType implements DataTypeInterface, ValueAnnotatingInterface
{
    use QueryGeometryTrait;

    public function getOptgroupLabel()
    {
        return 'Geography / geometry'; // @translate
    }

    public function prepareForm(PhpRenderer $view): void
    {
        // TODO Use js/css for geography. Currently mainly use to check wkt.
        // These assets are used in module Cartography too.
        $assetUrl = $view->plugin('assetUrl');
        $view->headLink()
            ->appendStylesheet($assetUrl('css/data-type-geometry.css', 'DataTypeGeometry'));
        $view->headScript()
            ->appendFile($assetUrl('vendor/terraformer-wkt/t-wkt.umd-2.2.1.js', 'DataTypeGeometry'), 'text/javascript', ['defer' => 'defer'])
            ->appendFile($assetUrl('js/data-type-geometry.js', 'DataTypeGeometry'), 'text/javascript', ['defer' => 'defer']);

        // Let a wkt value be drawn on a map instead of typed. Only adds the
        // editor's own script here; it loads Leaflet itself, on first use.
        $view->geometryMap()->prepareEditor();
    }

    public function isValid(array $valueObject)
    {
        return !empty($valueObject)
            && !empty($valueObject['@value'])
            && !empty($this->parseGeometry($valueObject['@value']));
    }

    public function hydrate(array $valueObject, Value $value, AbstractEntityAdapter $adapter): void
    {
        $string = strtoupper(preg_replace('/ {2,}/', ' ', trim((string) $valueObject['@value'])));
        $string = $this->normalizeWkt($string);
        $value->setValue($string);
        $value->setLang(null);
        $value->setUri(null);
        $value->setValueResource(null);
    }

    public function render(PhpRenderer $view, ValueRepresentation $value)
    {
        return (string) $value->value();
    }

    public function getFulltextText(PhpRenderer $view, ValueRepresentation $value)
    {
        return null;
    }

    /**
     * GeoJSON Specification (RFC 7946) is not used: it is not fully compliant
     * with json-ld.
     * @see https://github.com/json-ld/json-ld.org/issues/397
     * @link https://tools.ietf.org/html/rfc7946
     * @link http://www.opengeospatial.org/standards/geosparql
     *
     * {@inheritDoc}
     * @see \Omeka\DataType\DataTypeInterface::getJsonLd()
     */
    public function getJsonLd(ValueRepresentation $value)
    {
        // TODO Replace the srid by the uri and prepend it to the @value.
        // The default uri is http://www.opengis.net/def/crs/OGC/1.3/CRS84 (srid
        // 4326) according to the standard.
        // The srid is read from the prefix of the wkt, if any, without parsing
        // the whole geometry.
        $string = preg_replace('/\s+/', ' ', (string) $value->value());
        $srid = null;
        if (preg_match('/^\s*SRID\s*=\s*(\d+)\s*;\s*(.*)$/i', $string, $matches)) {
            $srid = (int) $matches[1] ?: null;
            $string = trim($matches[2]);
        }
        $result = [];
        $result['@value'] = $string;
        // Append the @type (keep the omeka "type").
        // Deprecated.
        // $result['@type'] = 'http://geovocab.org/geometry#asWKT';
        $result['@type'] = 'http://www.opengis.net/ont/geosparql#wktLiteral';
        if ($srid) {
            $result['srid'] = $srid;
        }
        return $result;
    }

    /**
     * Convert a wkt string (with or without srid) into a geometry array.
     *
     * @todo Check doctrine and terraformer parser for valid wkt (exemple: open polygon).
     *
     * @param string $value
     * @return array|null
     */
    public function parseGeometry($value): ?array
    {
        $value = $this->normalizeWkt(strtoupper((string) $value));
        try {
            $geometry = new GeoWktParser($value);
            $geometry = $geometry->parse();
        } catch (\Throwable $e) {
            return null;
        }
        return $geometry;
    }

    /**
     * Normalize a wkt into the syntax supported by the wkt parser.
     *
     * The points of a multipoint may be wrapped with parentheses, but the
     * parser does not support it, so "MULTIPOINT((0 0),(1 1))" is converted
     * into "MULTIPOINT(0 0,1 1)". Other geometries are unchanged.
     */
    public function normalizeWkt(string $wkt): string
    {
        return preg_replace_callback(
            '~(MULTIPOINT\s*(?:ZM|Z|M)?\s*)\(((?:\s*(?:\([^()]*\)|[^(),]+)\s*,)*\s*(?:\([^()]*\)|[^(),]+)\s*)\)~i',
            fn (array $matches): string => $matches[1] . '(' . implode(',', array_map(
                fn (string $point): string => trim($point, " \t\n\r()"),
                explode(',', $matches[2])
            )) . ')',
            $wkt
        );
    }

    public function valueAnnotationPrepareForm(PhpRenderer $view): void
    {
        $this->prepareForm($view);
    }

    public function valueAnnotationForm(PhpRenderer $view)
    {
        return $this->form($view);
    }

    abstract public function getEntityClass(): string;

    abstract public function getGeometryFromValue($value);
}
