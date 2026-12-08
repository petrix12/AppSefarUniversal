<?php

namespace Tests\Feature;

use App\Mail\CargaCliente;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CargaClienteMailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        Mail::fake();
        Schema::create('agclientes', function (Blueprint $table): void {
            $table->id();
            $table->string('IDCliente')->nullable();
        });
    }

    public function test_load_completion_mail_renders_without_optional_missing_fields(): void
    {
        $recipient = (new User())->forceFill(['name' => 'Persona de prueba', 'passport' => 'TEST-123']);
        Auth::setUser($recipient);

        $html = (new CargaCliente($recipient))->render();

        $this->assertStringContainsString('Gracias por actualizar su información genealógica', $html);
        $this->assertStringContainsString('Persona de prueba', $html);
        $this->assertStringNotContainsString('Los datos faltantes son:', $html);
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public function test_mail_uses_the_recipient_and_can_render_without_a_web_session(): void
    {
        Auth::forgetGuards();
        $recipient = (new User())->forceFill(['name' => '<script>Persona</script>', 'passport' => 'TEST-456']);
        $mail = new CargaCliente($recipient);

        $html = $mail->render();

        $this->assertStringContainsString('&lt;script&gt;Persona&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>Persona</script>', $html);
        $this->assertStringContainsString('POR ACTUALIZAR SU ÁRBOL GENEALÓGICO', $mail->subject);
        Mail::assertNothingOutgoing();
    }
}
