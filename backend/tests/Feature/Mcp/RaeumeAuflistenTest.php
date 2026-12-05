<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\InventarServer;
use App\Mcp\Tools\RaeumeAuflisten;
use App\Models\Box;
use App\Models\Item;
use App\Models\Room;

class RaeumeAuflistenTest extends McpTestCase
{
    public function test_listet_raeume_mit_boxen_und_gegenstaenden_inklusive_inhalt_der_boxen(): void
    {
        $keller = Room::factory()->create(['name' => 'Keller']);
        $box = Box::factory()->create(['room_id' => $keller->id]);
        Item::factory()->inRoom($keller)->create();
        $bohrer = Item::factory()->inBox($box)->create();
        Item::factory()->accessoryOf($bohrer)->create();
        Item::factory()->inRoom($keller)->withStatus('entsorgt')->create();
        Room::factory()->create(['name' => 'Estrich']);

        InventarServer::actingAs($this->mcpUser('viewer'))
            ->tool(RaeumeAuflisten::class)
            ->assertOk()
            ->assertSee("R{$keller->id} Keller · 1 Boxen · 3 Gegenstände")
            ->assertSee('Estrich · 0 Boxen · 0 Gegenstände')
            ->assertStructuredContentPath('raeume.0.name', 'Estrich');
    }

    public function test_ohne_raeume(): void
    {
        InventarServer::actingAs($this->mcpUser())
            ->tool(RaeumeAuflisten::class)
            ->assertOk()
            ->assertSee('Es gibt noch keine Räume.');
    }

    public function test_ist_als_nur_lesend_markiert(): void
    {
        InventarServer::actingAs($this->mcpUser())
            ->tool(RaeumeAuflisten::class)
            ->assertName('raeume-auflisten')
            ->assertTitle('Räume auflisten');

        $tool = (new RaeumeAuflisten)->toArray();
        $this->assertTrue($tool['annotations']['readOnlyHint']);
        $this->assertFalse($tool['annotations']['openWorldHint']);
    }
}
