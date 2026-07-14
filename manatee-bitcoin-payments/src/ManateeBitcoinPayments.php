<?php declare(strict_types=1);

namespace ManateeBitcoinPayments;

use ManateeBitcoinPayments\Installer\PaymentMethodInstaller;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\DeactivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;

class ManateeBitcoinPayments extends Plugin
{
    public function executeComposerCommands(): bool
    {
        return true;
    }

    public function install(InstallContext $installContext): void
    {
        parent::install($installContext);
        $this->getInstaller()->install($installContext->getContext());
    }

    public function update(UpdateContext $updateContext): void
    {
        parent::update($updateContext);
        $this->getInstaller()->install($updateContext->getContext());
    }

    public function activate(ActivateContext $activateContext): void
    {
        parent::activate($activateContext);
        $this->getInstaller()->activate($activateContext->getContext());
    }

    public function deactivate(DeactivateContext $deactivateContext): void
    {
        parent::deactivate($deactivateContext);
        $this->getInstaller()->deactivate($deactivateContext->getContext());
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);

        if ($uninstallContext->keepUserData()) {
            return;
        }

        $this->getInstaller()->uninstall($uninstallContext->getContext());
    }

    private function getInstaller(): PaymentMethodInstaller
    {
        return new PaymentMethodInstaller(
            $this->container->get('payment_method.repository'),
            $this->container->get('custom_field_set.repository'),
            $this->container->get('Doctrine\DBAL\Connection'),
        );
    }
}
