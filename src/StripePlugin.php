<?php
declare(strict_types=1);

namespace Shopagg\Stripe;

use App\Plugins\Contracts\PluginInterface;
use App\Plugins\PluginContext;

final class StripePlugin implements PluginInterface
{
    public function activate(PluginContext $context): void {}
    public function deactivate(PluginContext $context): void {}
    public function uninstall(PluginContext $context): void {}
}
