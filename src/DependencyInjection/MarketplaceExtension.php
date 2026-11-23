<?php

namespace Base\Marketplace\DependencyInjection;

use Base\Marketplace\Payment\DevGateway;
use Base\Bundle\AbstractBaseExtension;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

class MarketplaceExtension extends AbstractBaseExtension implements PrependExtensionInterface
{
    public function getConfiguration(array $config, ContainerBuilder $container): MarketplaceConfiguration
    {
        return new MarketplaceConfiguration();
    }

    /**
     * The bundle's attribute directory (#[OrderReference]), added to the paths omnibase's AttributeReader scans, and the
     * folder of the invoices' transmissions where omnisense/omnibill is installed. The rest is found where it is, on
     * either persistence (omnisense/omnibase 7.2's discovery): the entities of src/Entity, the enum column types of
     * src/Enum (#[ORM\Column(type: 'order_state')]).
     */
    public function prepend(ContainerBuilder $container): void
    {
        $container->prependExtensionConfig('base', ['attributes' => ['paths' => [\dirname(__DIR__) . '/Attribute']]]);

        // Where an invoice stands on an omnisense/omnibill gateway (Invoice\Transmission\Entity\InvoiceFlow):
        // mapped only with the family - a site without it has no such table, and needs none.
        if (class_exists('Omnibill\\Registry')) {
            $container->prependExtensionConfig('base', ['entity_folders' => ['include' => [
                \dirname(__DIR__) . '/Invoice/Transmission/Entity' => 'Base\\Marketplace\\Invoice\\Transmission\\Entity',
            ]]]);
        }
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        // Tag every gateway, the application's included: the instanceof rule
        // in config/services.php only reaches services defined in that file.
        $container->registerForAutoconfiguration(\Base\Marketplace\Payment\PaymentGatewayInterface::class)
            ->addTag('marketplace.payment_gateway');
        // Asked by Pricing whether an order is sold without VAT.
        $container->registerForAutoconfiguration(\Base\Marketplace\Pricing\VatExemptionInterface::class)
            ->addTag('marketplace.vat_exemption');

        // Who makes what is made to order: the bundle's suppliers and the application's.
        $container->registerForAutoconfiguration(\Base\Marketplace\Supply\SupplierInterface::class)
            ->addTag('marketplace.supplier');

        $loader = new PhpFileLoader($container, new FileLocator(\dirname(__DIR__, 2) . '/config'));
        $loader->load('services.php');

        // The "dev" gateway - paid by nobody, at once - exists in debug, and in the
        // demonstration (omnisense/omnibase's `demo` environment, which never runs in debug): nowhere else.
        $debug = $container->hasParameter('kernel.debug') && $container->getParameter('kernel.debug');
        $demo = $container->hasParameter('kernel.environment') && DevGateway::DEMO_ENVIRONMENT === $container->getParameter('kernel.environment');
        if ($debug || $demo) {
            $container->register(DevGateway::class)
                ->setAutowired(true)
                ->setAutoconfigured(true)
                ->addTag('marketplace.payment_gateway');
        }

        $processor = new Processor();
        $configuration = new MarketplaceConfiguration();
        $config = $processor->processConfiguration($configuration, $configs);

        // marketplace.default_currency, marketplace.gateways, marketplace.gateways.<slug>...
        $this->setConfiguration($container, $config, $configuration->getTreeBuilder()->buildTree()->getName());
    }
}
