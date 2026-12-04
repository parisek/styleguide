<?php

declare(strict_types=1);

namespace Parisek\Styleguide\Bridge\Symfony\DependencyInjection;

use Parisek\Styleguide\Bridge\Symfony\StyleguideAssetBaseResolverInterface;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Checks `styleguide.asset_base_resolver` while the container compiles, so a
 * typo in the service id, or a service of the wrong class, stops the boot and
 * names the key, instead of failing on the first catalogue request.
 *
 * It runs before the container is optimised, as TwigExtensionsPass does.
 *
 * @internal
 */
final class AssetBaseResolverPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('styleguide.factory')) {
            return;
        }

        $reference = $container->getDefinition('styleguide.factory')->getArguments()['$assetBaseResolver'] ?? null;
        if (!$reference instanceof Reference) {
            return;
        }

        $id = (string) $reference;

        try {
            $definition = $container->findDefinition($id);
            $class = $definition->getClass();
            // A child definition (`parent:`) inherits its class, and this pass
            // runs before Symfony resolves the inheritance: follow the parents.
            $seen = [$id => true];
            while ($class === null && $definition instanceof ChildDefinition) {
                $parent = $definition->getParent();
                // A parent cycle: leave it to Symfony's own circular-reference error.
                if (isset($seen[$parent])) {
                    return;
                }
                $seen[$parent] = true;
                $definition = $container->findDefinition($parent);
                $class = $definition->getClass();
            }
        } catch (ServiceNotFoundException $e) {
            throw new \LogicException(
                sprintf('The "styleguide.asset_base_resolver" service "%s" does not exist.', $id),
                0,
                $e,
            );
        }

        // Symfony refuses a public service without a class later in the
        // compile anyway; refuse it here, with the key in the message.
        if ($class === null) {
            throw new \LogicException(sprintf(
                'The "styleguide.asset_base_resolver" service "%s" must declare its class, also when a factory builds it.',
                $id,
            ));
        }

        $class = $container->getParameterBag()->resolveValue($class);
        if (!is_string($class) || !is_a($class, StyleguideAssetBaseResolverInterface::class, true)) {
            throw new \LogicException(sprintf(
                'The "styleguide.asset_base_resolver" service "%s" must implement %s%s.',
                $id,
                StyleguideAssetBaseResolverInterface::class,
                is_string($class) ? sprintf(', "%s" does not', $class) : '',
            ));
        }
    }
}
