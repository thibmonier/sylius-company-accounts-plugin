<?php

declare(strict_types=1);

namespace Tmonier\SyliusCompanyAccountsPlugin\DependencyInjection;

use Sylius\Bundle\CoreBundle\DependencyInjection\PrependDoctrineMigrationsTrait;
use Sylius\Bundle\ResourceBundle\DependencyInjection\Extension\AbstractResourceExtension;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Tmonier\SyliusAdminOrderCreationPlugin\Address\OrderAddressSourceInterface;
use Tmonier\SyliusAdminOrderCreationPlugin\Entity\AdminOrderCreationInterface;
use Tmonier\SyliusCompanyAccountsPlugin\Member\CompanyOrderEligibilityCheckerInterface;
use Tmonier\SyliusOrderHoldPlugin\AccountOwner\AccountOwnerResolverInterface;

final class TmonierSyliusCompanyAccountsExtension extends AbstractResourceExtension implements PrependExtensionInterface
{
    use PrependDoctrineMigrationsTrait;

    private const ADMIN_ORDER_CREATION_PARAMETER = 'tmonier_company_accounts.admin_order_creation_bridge';

    public function load(array $configs, ContainerBuilder $container): void
    {
        /** @var array{company_orders_roles: list<string>, driver: string, resources: array<string, mixed>} $config */
        $config = $this->processConfiguration(new Configuration(), $configs);

        $this->registerResources('tmonier_company_accounts', $config['driver'], $config['resources'], $container);
        $container->setParameter('tmonier_company_accounts.company_orders_roles', array_values(array_unique($config['company_orders_roles'])));

        $container->registerForAutoconfiguration(CompanyOrderEligibilityCheckerInterface::class)
            ->addTag('tmonier_company_accounts.company_order_eligibility_checker')
        ;

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../config'));
        $loader->load('services.php');

        // Optional bridge: the company becomes the account owner of the order-hold kernel
        // (shared trade credit...) only when tmonier/sylius-order-hold-plugin is installed.
        if (interface_exists(AccountOwnerResolverInterface::class)) {
            $loader->load('services/order_hold.php');
        }

        // Optional bridge: staff orders of tmonier/sylius-admin-order-creation-plugin count
        // for the member's company (set at prepend time, when the other extensions are known).
        if (true === ($container->hasParameter(self::ADMIN_ORDER_CREATION_PARAMETER) ? $container->getParameter(self::ADMIN_ORDER_CREATION_PARAMETER) : false)) {
            $loader->load('services/admin_order_creation.php');

            // The address sources exist from version 1.1 of that plugin.
            if (interface_exists(OrderAddressSourceInterface::class)) {
                $loader->load('services/admin_order_address_source.php');
            }
        }
    }

    public function prepend(ContainerBuilder $container): void
    {
        // Grids are processed before this extension is loaded: the model class parameters have
        // to exist at prepend time.
        $configs = array_map(
            static fn (mixed $config): array => array_filter(array_intersect_key((array) $config, ['resources' => true]), static fn (mixed $value): bool => null !== $value),
            $container->getExtensionConfig($this->getAlias()),
        );
        /** @var array{resources: array<string, array{classes: array{model: string}}>} $config */
        $config = $this->processConfiguration(new Configuration(), $configs);
        foreach ($config['resources'] as $name => $resource) {
            $container->setParameter(sprintf('tmonier_company_accounts.model.%s.class', $name), $resource['classes']['model']);
        }

        $container->setParameter(
            self::ADMIN_ORDER_CREATION_PARAMETER,
            $container->hasExtension('tmonier_sylius_admin_order_creation') && interface_exists(AdminOrderCreationInterface::class),
        );

        $container->prependExtensionConfig('doctrine', [
            'orm' => [
                'mappings' => [
                    'TmonierSyliusCompanyAccountsPlugin' => [
                        'type' => 'xml',
                        'dir' => 'config/doctrine',
                        'prefix' => 'Tmonier\SyliusCompanyAccountsPlugin\Entity',
                        'is_bundle' => true,
                    ],
                ],
            ],
        ]);

        if ($container->hasExtension('api_platform')) {
            $container->prependExtensionConfig('api_platform', [
                'mapping' => ['paths' => [\dirname(__DIR__, 2) . '/config/api_platform', __DIR__ . '/../Api/Shop']],
            ]);
        }

        $this->prependDoctrineMigrations($container);
    }

    public function getAlias(): string
    {
        return 'tmonier_sylius_company_accounts';
    }

    protected function getMigrationsNamespace(): string
    {
        return 'Tmonier\SyliusCompanyAccountsPlugin\Migrations';
    }

    protected function getMigrationsDirectory(): string
    {
        return '@TmonierSyliusCompanyAccountsPlugin/src/Migrations';
    }

    protected function getNamespacesOfMigrationsExecutedBefore(): array
    {
        return [
            'Sylius\Bundle\CoreBundle\Migrations',
        ];
    }
}
