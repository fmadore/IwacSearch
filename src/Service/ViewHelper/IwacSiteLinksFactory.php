<?php

declare(strict_types=1);

namespace IwacSearch\Service\ViewHelper;

use IwacSearch\View\Helper\IwacSiteLinks;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

/**
 * Reads IWAC-SEO's identifier-URL switch from the merged config, where it is
 * absent whenever that module is not active.
 */
final class IwacSiteLinksFactory implements FactoryInterface
{
    /**
     * @param  mixed $requestedName
     * @param  array<string, mixed>|null $options
     */
    public function __invoke(
        ContainerInterface $container,
        $requestedName,
        ?array $options = null
    ): IwacSiteLinks {
        $config = $container->get('Config');
        return new IwacSiteLinks(IwacSiteLinks::identifierUrlsFrom(is_array($config) ? $config : []));
    }
}
