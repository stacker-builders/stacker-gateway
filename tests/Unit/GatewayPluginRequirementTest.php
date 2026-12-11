<?php

namespace Tests\Unit;

use App\Support\GatewayPluginRequirement;
use Tests\TestCase;

class GatewayPluginRequirementTest extends TestCase
{
    public function test_linaopenx_is_unlocked_without_plugin(): void
    {
        $this->assertNull(GatewayPluginRequirement::requiredPluginSlug(
            config('gateways.gateways.linaopenx')
        ));
        $this->assertTrue(GatewayPluginRequirement::isUnlocked('linaopenx'));
    }

    public function test_non_plugin_gateway_is_unlocked(): void
    {
        $this->assertTrue(GatewayPluginRequirement::isUnlocked('efi'));
        $this->assertTrue(GatewayPluginRequirement::isUnlocked('pagarme'));
    }

    public function test_ui_props_do_not_mark_lina_as_plugin_locked(): void
    {
        $def = config('gateways.gateways.linaopenx');
        $this->assertIsArray($def);
        $props = GatewayPluginRequirement::uiPropsForDefinition($def);
        $this->assertFalse($props['plugin_locked']);
        $this->assertNull($props['requires_plugin']);
        $this->assertNull($props['plugin_locked_title']);
        $this->assertNull($props['plugin_locked_message']);
    }
}
