<?php declare(strict_types=1);

namespace DataTypeGeometry\Service\Form;

use DataTypeGeometry\Form\ConfigForm;
use Psr\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class ConfigFormFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        $moduleManager = $services->get('Omeka\ModuleManager');
        $isActive = function (string $name) use ($moduleManager): bool {
            $module = $moduleManager->getModule($name);
            return $module && $module->getState() === \Omeka\Module\Manager::STATE_ACTIVE;
        };
        $options = ($options ?? []) + [
            'is_annotate_active' => $isActive('Annotate'),
            'is_cartography_active' => $isActive('Cartography'),
        ];
        $form = new ConfigForm(null, $options);
        return $form
            ->setDatabaseVersion($services->get('ViewHelperManager')->get('databaseVersion'))
            ->setConnection($services->get('Omeka\Connection'))
            ->setTranslator($services->get('MvcTranslator'))
            ->setUrlHelper($services->get('ViewHelperManager')->get('url'));
    }
}
