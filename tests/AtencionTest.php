<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AtencionTest extends TestCase {

    public function testAltaConAgenteSinEstadoPedidoQuedaNuevo(): void {
        $this->assertSame(1, PluginRoundRobinAtencion::estadoAlta(null, 2, false));
        $this->assertSame(1, PluginRoundRobinAtencion::estadoAlta(1, 2, false));
    }

    public function testAltaRespetaEstadoPedidoYReglas(): void {
        $this->assertSame(2, PluginRoundRobinAtencion::estadoAlta(2, 2, false));
        $this->assertSame(2, PluginRoundRobinAtencion::estadoAlta(null, 2, true));
        $this->assertSame(4, PluginRoundRobinAtencion::estadoAlta(4, 4, false));
    }

    public function testAsignarNoSacaDeNuevo(): void {
        $this->assertSame('quitar', PluginRoundRobinAtencion::estadoActualizacion(1, 2, true));
        $this->assertSame('bloquear', PluginRoundRobinAtencion::estadoActualizacion(1, null, false));
        $this->assertSame('bloquear', PluginRoundRobinAtencion::estadoActualizacion(1, 1, false));
    }

    public function testCambioManualSeRespeta(): void {
        $this->assertSame('nada', PluginRoundRobinAtencion::estadoActualizacion(1, 2, false));
        $this->assertSame('nada', PluginRoundRobinAtencion::estadoActualizacion(1, 4, false));
        $this->assertSame('nada', PluginRoundRobinAtencion::estadoActualizacion(2, 2, true));
    }
}
