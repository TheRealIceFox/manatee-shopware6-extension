<?php declare(strict_types=1);

namespace ManateeBitcoinPayments;

use ManateeBitcoinPayments\Installer\PaymentMethodInstaller;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\DeactivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;

class ManateeBitcoinPayments extends Plugin
{
    public function install(InstallContext $installContext): void
    {
        parent::install($installContext);
        $this->getInstaller()->install(Context::createDefaultContext());
    }

    public function update(UpdateContext $updateContext): void
    {
        parent::update($updateContext);
        $this->getInstaller()->install(Context::createDefaultContext());
    }

    public function activate(ActivateContext $activateContext): void
    {
        parent::activate($activateContext);
        $this->getInstaller()->activate(Context::createDefaultContext());
    }

    public function deactivate(DeactivateContext $deactivateContext): void
    {
        parent::deactivate($deactivateContext);
        $this->getInstaller()->deactivate(Context::createDefaultContext());
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);

        if ($uninstallContext->keepUserData()) {
            return;
        }

        $this->getInstaller()->uninstall(Context::createDefaultContext());
    }

    private function getInstaller(): PaymentMethodInstaller
    {
        return new PaymentMethodInstaller(
            $this->container->get('payment_method.repository'),
            $this->container->get('custom_field_set.repository')
        );
    }
}
