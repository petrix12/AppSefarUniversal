<?php
namespace Tests\Feature;
use App\Models\{User,Lead,CrmCaptureAsset,CrmCaptureEvent,AutomationRule,AutomationRun};
use App\Services\AutomationEngine;
use Illuminate\Support\Facades\{DB,Schema,Http,Mail,Notification,URL};
use Illuminate\Support\Str;
use Spatie\Permission\Models\{Role,Permission};
use Tests\TestCase;

class CrmCaptureTest extends TestCase
{
    private User $admin;
    protected function setUp(): void
    {
        parent::setUp();config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','cache.default'=>'array','app.key'=>'base64:'.base64_encode(str_repeat('c',32))]);DB::purge('sqlite');
        $this->artisan('migrate',['--path'=>['database/migrations/2014_10_12_000000_create_users_table.php','database/migrations/2021_03_08_173429_create_permission_tables.php',
            'database/migrations/2026_11_23_090000_create_leads_table.php','database/migrations/2026_08_27_100000_create_automation_engine_tables.php',
            'database/migrations/2026_12_18_130000_create_crm_capture_tools.php','database/migrations/2026_12_18_140000_create_crm_capture_owner_notifications.php']])->assertSuccessful();
        Schema::table('users',fn ($t)=>$t->unsignedBigInteger('owner_id')->nullable());
        Schema::create('notifications',function ($t) { $t->uuid('id')->primary();$t->string('type');$t->morphs('notifiable');$t->text('data');$t->timestamp('read_at')->nullable();$t->timestamps(); });
        foreach (['Cliente','Administrador','Ventas'] as $role) Role::findOrCreate($role);
        Role::findByName('Administrador')->givePermissionTo(Permission::findOrCreate('administrador'));
        $this->admin=User::factory()->create(['name'=>'Alejandro Díaz','email'=>'admin@correo.invalid'])->syncRoles('Administrador');
        $this->withoutMiddleware(\App\Http\Middleware\AuditRequests::class);Http::preventStrayRequests();Mail::fake();Notification::fake();
    }
    private function asset(string $type='form'): CrmCaptureAsset { return CrmCaptureAsset::create(['slug'=>(string)Str::uuid(),'name'=>'Contacto España','type'=>$type,'title'=>'Da el próximo paso','body'=>'Estamos para acompañarte.','button'=>'Enviar','is_active'=>true,'owner_id'=>$this->admin->id,
        'target_url'=>$type==='cta'?'https://sefaruniversal.com/':null,'fields'=>$type==='form'?[
            ['key'=>'name','label'=>'Nombre','type'=>'text','required'=>true],['key'=>'email','label'=>'Correo','type'=>'email','required'=>true],
            ['key'=>'interest','label'=>'Interés','type'=>'select','required'=>true,'options'=>['España','Portugal']],
        ]:[]]); }
    private function submitUrl(CrmCaptureAsset $asset, ?string $token=null): string { return URL::temporarySignedRoute('crm.capture.submit',now()->addHour(),array_filter(['slug'=>$asset->slug,'recipient_token'=>$token])); }
    private function personalUrl(CrmCaptureAsset $asset,User|Lead $person): string {
        return app(\App\Services\CrmCaptureLinks::class)->forEmail($person->email)->url($asset);
    }
    private function recipientToken(string $url): string { parse_str(parse_url($url,PHP_URL_QUERY) ?: '',$query);return $query['recipient_token']; }
    private function formAction(string $html): string {
        $dom=new \DOMDocument;@$dom->loadHTML($html);return $dom->getElementsByTagName('form')->item(0)->getAttribute('action');
    }
    private function emailLink(string $html): string {
        $dom=new \DOMDocument;@$dom->loadHTML($html);return (new \DOMXPath($dom))->query('//table[contains(@class,"sefar-email-capture")]//a[@href]')->item(0)->getAttribute('href');
    }
    private function enforceTurnstile(): void
    {
        config(['registration_security.turnstile.enabled'=>true,'registration_security.turnstile.site_key'=>'capture-site-key',
            'registration_security.turnstile.secret_key'=>'private-capture-secret','registration_security.turnstile.hostnames'=>['sefar.test']]);
    }
    public function test_a_valid_captcha_cannot_create_leads_responses_or_automations_for_blocked_names_emails_or_a_honeypot(): void
    {
        $asset=$this->asset();$this->enforceTurnstile();
        Http::fake(['challenges.cloudflare.com/*'=>Http::response(['success'=>true,'hostname'=>'sefar.test','action'=>'form_submit'])]);
        foreach (['name'=>'TEST2 PROBE2','email'=>'qa17976502213516658@ex.com','website'=>'bot'] as $field=>$value) {
            $payload=['request_id'=>(string)Str::uuid(),'answers'=>['name'=>'María García','email'=>'maria@correo.invalid','interest'=>'España'],
                'cf-turnstile-response'=>(string)Str::uuid()];
            if ($field==='website') $payload[$field]=$value;else $payload['answers'][$field]=$value;
            $this->postJson($this->submitUrl($asset),$payload)->assertUnprocessable()->assertJsonValidationErrors($field==='website'?'website':'answers.'.$field);
        }
        $this->assertDatabaseCount('leads',0);$this->assertDatabaseCount('crm_capture_events',0);$this->assertDatabaseCount('automation_runs',0);
        Mail::assertNothingOutgoing();Notification::assertNothingSent();Http::assertSentCount(3);
    }
    public function test_a_real_website_answer_is_not_confused_with_the_outer_honeypot_field(): void
    {
        $asset=$this->asset();
        $asset->update(['fields'=>array_merge($asset->fields,[['key'=>'website','label'=>'Tu sitio web','type'=>'text','required'=>false]])]);
        $this->postJson($this->submitUrl($asset),['request_id'=>(string)Str::uuid(),'website'=>'',
            'answers'=>['name'=>'María García','email'=>'maria@correo.invalid','interest'=>'España','website'=>'https://empresa.test']])->assertOk();
        $this->assertDatabaseCount('leads',1);$this->assertDatabaseCount('crm_capture_events',1);
        $this->assertSame('https://empresa.test',CrmCaptureEvent::sole()->data['website']);
    }
    public function test_turnstile_is_automatic_for_every_published_form_and_cta_including_personal_email_links(): void
    {
        $this->enforceTurnstile();
        $person=User::factory()->create(['email'=>'captcha-recipient@correo.invalid'])->syncRoles('Cliente');
        foreach (['form'=>'form_submit','cta'=>'cta_submit'] as $type=>$action) {
            $asset=$this->asset($type);
            $page=$this->get($this->personalUrl($asset,$person))->assertOk()->assertSee('capture-site-key')
                ->assertSee('data-action="'.$action.'"',false)->assertSee('challenges.cloudflare.com/turnstile/v0/api.js')
                ->assertDontSee('private-capture-secret');
            if ($folder=getenv('SEFAR_SECURITY_PREVIEW_DIR')) file_put_contents($folder.'/capture-'.$type.'.html',$page->getContent());
            $this->actingAs($this->admin)->get(route('crm.capture.edit',$asset))->assertOk()
                ->assertSee('Protección automática con Cloudflare Turnstile')->assertSee('Activa para todos los formularios');
            auth()->logout();
        }
        $this->assertDatabaseCount('crm_capture_events',0);$this->assertDatabaseCount('leads',0);Http::assertNothingSent();
    }
    public function test_missing_or_invalid_captcha_cannot_create_form_responses_leads_notifications_or_automations(): void
    {
        $this->enforceTurnstile();Http::fake(['challenges.cloudflare.com/*'=>Http::response(['success'=>false])]);
        foreach (['form','cta'] as $type) {
            $asset=$this->asset($type);$payload=['request_id'=>(string)Str::uuid(),'turnstile_enabled'=>false,
                'answers'=>['name'=>'Nombre','email'=>'captcha@correo.invalid','interest'=>'España']];
            $this->postJson($this->submitUrl($asset),$payload)->assertUnprocessable()->assertJsonValidationErrors('captcha');
            $this->postJson($this->submitUrl($asset),$payload+['cf-turnstile-response'=>'invalid-'.$type])
                ->assertUnprocessable()->assertJsonValidationErrors('captcha');
        }
        $this->assertDatabaseCount('crm_capture_events',0);$this->assertDatabaseCount('leads',0);$this->assertDatabaseCount('automation_runs',0);
        Notification::assertNothingSent();Mail::assertNothingOutgoing();Http::assertSentCount(2);
    }
    public function test_form_and_cta_accept_only_their_captcha_action_and_reject_replayed_tokens(): void
    {
        $this->enforceTurnstile();
        $fakeAction='register';
        Http::fake(['challenges.cloudflare.com/*'=>function () use (&$fakeAction) {
            return Http::response(['success'=>true,'hostname'=>'sefar.test','action'=>$fakeAction]);
        }]);
        foreach (['form'=>'form_submit','cta'=>'cta_submit'] as $type=>$action) {
            $asset=$this->asset($type);$payload=['request_id'=>(string)Str::uuid(),'cf-turnstile-response'=>'unique-'.$type,
                'answers'=>['name'=>'María','email'=>'valid-'.$type.'@correo.invalid','interest'=>'España']];
            $fakeAction='register';
            $this->postJson($this->submitUrl($asset),$payload)->assertUnprocessable();
            $fakeAction=$action;
            $this->postJson($this->submitUrl($asset),$payload)->assertOk();
            $this->postJson($this->submitUrl($asset),$payload)->assertUnprocessable()->assertJsonValidationErrors('captcha');
            $event=$asset->events()->sole();$this->assertArrayNotHasKey('cf-turnstile-response',$event->data);
        }
        $this->assertDatabaseCount('crm_capture_events',2);$this->assertDatabaseCount('leads',1);
    }
    public function test_captcha_failure_preserves_answers_and_personal_identity_without_api_sessions(): void
    {
        $this->enforceTurnstile();$asset=$this->asset();
        $person=User::factory()->create(['email'=>'captcha-retry@correo.invalid'])->syncRoles('Cliente');
        $token=$this->recipientToken($this->personalUrl($asset,$person));
        $payload=['request_id'=>(string)Str::uuid(),'answers'=>['name'=>'Nombre corregido','email'=>'answer@correo.invalid','interest'=>'Portugal']];
        $page=$this->post($this->submitUrl($asset,$token),$payload)->assertUnprocessable()->assertSee('Completa de nuevo la verificación de seguridad.')
            ->assertSee('value="Nombre corregido"',false)->assertSee('value="answer@correo.invalid"',false)->assertSee('capture-site-key');
        $this->assertSame($token,$this->recipientToken($this->formAction($page->getContent())));
        Http::fake(['challenges.cloudflare.com/*'=>Http::response('Unavailable',503)]);
        $this->postJson($this->submitUrl($asset,$token),$payload+['cf-turnstile-response'=>'provider-offline'])
            ->assertStatus(503)->assertHeader('Retry-After','60')->assertJsonValidationErrors('captcha');
        $this->assertDatabaseCount('crm_capture_events',0);Notification::assertNothingSent();Mail::assertNothingOutgoing();
    }
    public function test_form_limits_are_shared_between_assets_and_cannot_be_reset_by_changing_the_form(): void
    {
        config(['registration_security.capture_per_minute'=>2]);
        $first=$this->asset();$second=$this->asset();
        foreach ([$first,$second] as $asset) $this->postJson($this->submitUrl($asset),['request_id'=>(string)Str::uuid(),
            'answers'=>['name'=>'Persona','email'=>'rate@correo.invalid','interest'=>'España']])->assertOk();
        $this->postJson($this->submitUrl($first),['request_id'=>(string)Str::uuid(),
            'answers'=>['name'=>'Otra','email'=>'different@correo.invalid','interest'=>'Portugal']])->assertStatus(429)->assertHeader('Retry-After');
        $this->assertDatabaseCount('crm_capture_events',2);$this->assertDatabaseCount('leads',1);
    }
    public function test_email_recipient_opens_a_personal_prefilled_form_without_login_or_sensitive_profile_fields(): void
    {
        $asset=$this->asset();$asset->update(['fields'=>array_merge($asset->fields,[
            ['key'=>'phone','label'=>'Teléfono','type'=>'tel','required'=>false],['key'=>'date_of_birth','label'=>'Nacimiento','type'=>'date','required'=>false],
            ['key'=>'password','label'=>'Otro dato','type'=>'text','required'=>false],['key'=>'consent','label'=>'Acepto','type'=>'checkbox','required'=>false],
        ])]);
        $person=User::factory()->create(['name'=>'María "Pérez"','email'=>'maria@correo.invalid','phone'=>'+34 600 123 456','date_of_birth'=>'1990-06-15','password_md5'=>'never-reveal-this'])->syncRoles('Cliente');
        $blocks=app(\App\Services\EmailCaptureBlocks::class);$source='<p>'.$blocks->token($asset->slug).'</p>';
        $this->assertStringNotContainsString('recipient_token',$blocks->html($source));
        $email=(new \Symfony\Component\Mime\Email)->to($person->email)->html($source)->text($blocks->token($asset->slug));
        (new \App\Listeners\ApplyAppEmailTemplate)->handle(new \Illuminate\Mail\Events\MessageSending($email));
        $url=$this->emailLink($email->getHtmlBody());$this->assertStringContainsString('recipient_token=',$url);$this->assertStringNotContainsString($person->email,urldecode($url));
        $this->assertStringContainsString($url,$email->getTextBody());
        $page=$this->get($url)->assertOk()->assertHeader('Referrer-Policy','no-referrer')->assertHeader('X-Robots-Tag','noindex, nofollow');
        $this->assertStringContainsString('no-store',$page->headers->get('Cache-Control'));
        $page->assertSee('value="María &quot;Pérez&quot;"',false)->assertSee('value="maria@correo.invalid"',false)->assertSee('value="+34 600 123 456"',false)->assertSee('value="1990-06-15"',false);
        $page->assertDontSee('never-reveal-this')->assertDontSee($person->password)->assertDontSee('checked',false);
        $this->get(route('crm.capture.public',['slug'=>$asset->slug,'client_id'=>$person->id,'email'=>$person->email]))->assertOk()->assertDontSee('value="maria@correo.invalid"',false);
        $action=$this->formAction($page->getContent());$this->assertSame($this->recipientToken($url),$this->recipientToken($action));
        $this->assertSame(0,CrmCaptureEvent::count());$this->assertSame(0,AutomationRun::count());
        if ($folder=getenv('SEFAR_EMAIL_CAPTURE_DIR')) {
            if (!is_dir($folder)) mkdir($folder,0777,true);
            $html=preg_replace_callback('~https?://[^/"\s]+/((?:css|js|img)/[^"\s<>]*)~',fn ($m)=>'file:///'.str_replace('\\','/',public_path()).'/'.$m[1],$page->getContent());
            file_put_contents($folder.'/prefilled-form.html',$html);
        }
    }
    public function test_personal_submission_stays_on_the_original_crm_record_when_email_is_edited_and_is_idempotent(): void
    {
        $this->artisan('migrate',['--path'=>['database/migrations/2026_11_23_110000_create_crm_activities_and_quotes.php']])->assertSuccessful();
        $asset=$this->asset();$person=User::factory()->create(['name'=>'María original','email'=>'maria@correo.invalid'])->syncRoles('Cliente');
        $other=User::factory()->create(['email'=>'otro@correo.invalid'])->syncRoles('Cliente');
        $token=$this->recipientToken($this->personalUrl($asset,$person));
        $payload=['request_id'=>(string)Str::uuid(),'client_id'=>$other->id,'answers'=>['name'=>'María corregido','email'=>$other->email,'interest'=>'Portugal']];
        $this->postJson($this->submitUrl($asset,$token),$payload)->assertOk();$this->postJson($this->submitUrl($asset,$token),$payload)->assertOk();
        $event=CrmCaptureEvent::sole();$this->assertSame($person->id,$event->client_id);$this->assertSame($other->email,$event->data['email']);
        $this->assertSame(0,Lead::count());$this->assertSame('María original',$person->fresh()->name);$this->assertSame('maria@correo.invalid',$person->fresh()->email);
        $this->assertSame($person->id,\App\Models\CrmActivity::sole()->client_id);$this->assertStringContainsString('#'.$event->id,\App\Models\CrmActivity::sole()->details);
        $otherToken=$this->recipientToken($this->personalUrl($asset,$other));$this->postJson($this->submitUrl($asset,$otherToken),$payload)->assertConflict();
        $this->postJson($this->submitUrl($asset),$payload)->assertConflict();$this->assertSame(1,CrmCaptureEvent::count());
    }
    public function test_personal_links_reject_tampering_cross_form_reuse_expiration_and_changed_profile_email(): void
    {
        $asset=$this->asset();$other=$this->asset();$person=User::factory()->create(['email'=>'secure@correo.invalid'])->syncRoles('Cliente');
        $url=$this->personalUrl($asset,$person);$token=$this->recipientToken($url);
        $this->get($url.'x')->assertForbidden();$this->get(route('crm.capture.public',['slug'=>$other->slug,'recipient_token'=>$token]))->assertForbidden();
        $this->postJson($this->submitUrl($other,$token),['request_id'=>(string)Str::uuid(),'answers'=>['name'=>'A','email'=>$person->email,'interest'=>'España']])->assertForbidden();
        $person->update(['email'=>'changed@correo.invalid']);$this->get($url)->assertGone();$person->update(['email'=>'secure@correo.invalid']);
        $this->travel(31)->days();$this->get($url)->assertGone();$this->travelBack();
        $person->syncRoles('Ventas');$this->get($url)->assertGone();$this->assertSame(0,CrmCaptureEvent::count());
        $this->get(route('crm.capture.public',['slug'=>$asset->slug,'recipient_token'=>['invalid']]))->assertForbidden();
    }
    public function test_shared_recipient_envelopes_and_staff_previews_do_not_contain_personal_capabilities(): void
    {
        $asset=$this->asset();$person=User::factory()->create(['email'=>'private@correo.invalid','name'=>'Nombre privado'])->syncRoles('Cliente');
        $source='<p>'.app(\App\Services\EmailCaptureBlocks::class)->token($asset->slug).'</p>';
        foreach (['addTo','cc','bcc'] as $method) {
            $email=(new \Symfony\Component\Mime\Email)->to($person->email)->html($source);$email->$method('copy@correo.invalid');
            (new \App\Listeners\ApplyAppEmailTemplate)->handle(new \Illuminate\Mail\Events\MessageSending($email));
            $this->assertStringNotContainsString('recipient_token=',$email->getHtmlBody());
        }
        $email=(new \Symfony\Component\Mime\Email)->to($this->admin->email)->html($source);
        (new \App\Listeners\ApplyAppEmailTemplate)->handle(new \Illuminate\Mail\Events\MessageSending($email));
        $this->assertStringNotContainsString('recipient_token=',$email->getHtmlBody());
        $this->actingAs($this->admin)->getJson(route('crm.capture.email-options'))->assertOk()->assertDontSee('recipient_token');
    }
    public function test_cta_keeps_the_recipient_when_it_opens_its_form_and_records_the_explicit_click(): void
    {
        $form=$this->asset();$cta=$this->asset('cta');$cta->update(['form_id'=>$form->id]);
        $person=User::factory()->create(['name'=>'Ana Díaz','email'=>'ana@correo.invalid'])->syncRoles('Cliente');
        $url=$this->personalUrl($cta,$person);$page=$this->get($url)->assertOk();$this->assertSame(0,CrmCaptureEvent::count());
        $result=$this->post($this->formAction($page->getContent()),['request_id'=>(string)Str::uuid()])->assertRedirect();
        $target=$result->headers->get('Location');$this->assertStringContainsString($form->slug,$target);$this->assertStringContainsString('recipient_token=',$target);
        $this->get($target)->assertOk()->assertSee('value="ana@correo.invalid"',false)->assertSee('value="Ana Díaz"',false);
        $this->assertSame($person->id,CrmCaptureEvent::sole()->client_id);$this->assertSame('crm.cta_clicked',CrmCaptureEvent::sole()->kind);
    }
    public function test_campaign_prefill_survives_tracking_while_preview_stays_anonymous_and_each_recipient_is_separate(): void
    {
        $asset=$this->asset();$person=User::factory()->create(['email'=>'campaign@correo.invalid','name'=>'Ana enviada'])->syncRoles('Cliente');
        $other=User::factory()->create(['email'=>'other@correo.invalid'])->syncRoles('Cliente');
        $renderer=app(\App\Services\MarketingEmailRenderer::class);$source='<p>'.app(\App\Services\EmailCaptureBlocks::class)->token($asset->slug).'</p>';
        $campaign=new \App\Models\MarketingCampaign(['subject'=>'Siguiente paso','body_html'=>$source,'body_text'=>'Revise su formulario.']);
        $recipient=new \App\Models\MarketingCampaignRecipient(['email'=>$person->email,'first_name'=>'Ana','tracking_token'=>'prefilled-capture']);$recipient->setAttribute('attributes',[]);
        $this->assertStringNotContainsString('recipient_token=',$renderer->preview('Prueba',$source,null,$recipient)['html']);
        $result=$renderer->render($campaign,$recipient);$tracked=$this->emailLink($result['html']);
        $route=app('router')->getRoutes()->match(\Illuminate\Http\Request::create($tracked));
        $destination=base64_decode(strtr($route->parameter('url'),'-_','+/'));
        $this->assertStringContainsString('recipient_token=',$destination);$this->assertStringContainsString($destination,$result['text']);
        $this->get($destination)->assertOk()->assertSee('value="Ana enviada"',false)->assertDontSee('value="'.$other->email.'"',false);
        $email=(new \Symfony\Component\Mime\Email)->to($person->email)->html($result['html'])->text($result['text']);
        (new \App\Listeners\ApplyAppEmailTemplate)->handle(new \Illuminate\Mail\Events\MessageSending($email));
        $this->assertSame($tracked,$this->emailLink($email->getHtmlBody()));
        $recipient->email=$other->email;$otherResult=$renderer->render($campaign,$recipient);$this->assertNotSame($result['text'],$otherResult['text']);
        $this->assertSame(0,CrmCaptureEvent::count());
    }
    public function test_invalid_form_keeps_entered_answers_and_the_original_personal_link_for_retry(): void
    {
        $asset=$this->asset();$asset->update(['fields'=>array_merge($asset->fields,[['key'=>'question','label'=>'Pregunta','type'=>'textarea','required'=>false],['key'=>'consent','label'=>'Acepto','type'=>'checkbox','required'=>false]])]);
        $person=User::factory()->create(['email'=>'retry@correo.invalid'])->syncRoles('Cliente');$token=$this->recipientToken($this->personalUrl($asset,$person));
        $payload=['request_id'=>(string)Str::uuid(),'answers'=>['name'=>'Nombre corregido','email'=>'incorrecto','interest'=>'Portugal','question'=>'Mi pregunta <personal>','consent'=>'1']];
        $page=$this->post($this->submitUrl($asset,$token),$payload)->assertUnprocessable()->assertSee('value="Nombre corregido"',false)->assertSee('value="incorrecto"',false)->assertSee('value="Portugal" selected',false)->assertSee('Mi pregunta &lt;personal&gt;',false)->assertSee('checked',false);
        $this->assertSame($token,$this->recipientToken($this->formAction($page->getContent())));
        $payload['answers']['email']='corrected@correo.invalid';$this->post($this->formAction($page->getContent()),$payload)->assertRedirect();
        $this->assertSame($person->id,CrmCaptureEvent::sole()->client_id);$this->assertSame('Mi pregunta <personal>',CrmCaptureEvent::sole()->data['question']);
    }
    public function test_cos_and_quote_followup_use_the_represented_recipient_in_their_compiled_email_cards(): void
    {
        $this->artisan('migrate',['--path'=>['database/migrations/2026_12_02_150100_create_cos_status_email_templates_table.php']])->assertSuccessful();
        $asset=$this->asset();$person=User::factory()->create(['email'=>'compiled@correo.invalid','name'=>'Persona de la propuesta'])->syncRoles('Cliente');
        $marker=app(\App\Services\EmailCaptureBlocks::class)->token($asset->slug);
        \App\Models\CosStatusEmailTemplate::create(['scope_key'=>'default','subject'=>'Su proceso','body_html'=>'<p>'.$marker.'</p>','enabled'=>true]);
        $cos=app(\App\Services\CosStatusEmailTemplates::class)->render($person,['status_name'=>'Revisión'],null);
        $cosUrl=$this->emailLink($cos['html']);$this->assertStringContainsString($cosUrl,$cos['text']);
        $this->get($cosUrl)->assertOk()->assertSee('value="compiled@correo.invalid"',false);
        $quote=new \App\Models\CrmQuote;$quote->setRelation('client',$person);$quote->setRelation('lead',null);
        $snapshot=['number'=>'COT-2026-000001','recipient'=>$person->name,'recipient_email'=>$person->email,'service_name'=>'España','total'=>100,'currency'=>'EUR',
            'content'=>['email_subject'=>'Su propuesta','email_body'=>$marker]];
        $delivery=new \App\Models\CrmQuoteDelivery(['snapshot'=>$snapshot,'token'=>'local-test-delivery','kind'=>'followup','message_body'=>'Respetado/a {{nombre}},'."\n\n".$marker]);
        $delivery->setRelation('quote',$quote);$html=(new \App\Mail\CrmQuoteMail($delivery))->render();
        $quoteUrl=$this->emailLink($html);$this->assertStringContainsString('recipient_token=',$quoteUrl);
        $this->assertStringContainsString(e(route('quotes.public.unsubscribe.show',$delivery->token)),$html);
        $this->get($quoteUrl)->assertOk()->assertSee('value="Persona de la propuesta"',false);
        $this->assertSame(0,CrmCaptureEvent::count());Mail::assertNothingOutgoing();
    }
    public function test_crm_response_history_is_readable_only_by_admin_or_assigned_staff_and_is_paginated(): void
    {
        $asset=$this->asset();$person=User::factory()->create(['name'=>'Representada','email'=>'history@correo.invalid'])->syncRoles('Cliente');
        $other=User::factory()->create(['email'=>'separate@correo.invalid'])->syncRoles('Cliente');
        $permission=Permission::findOrCreate('crud.users.index');$this->admin->givePermissionTo($permission);
        $seller=User::factory()->create()->syncRoles('Ventas')->givePermissionTo($permission);$person->update(['owner_id'=>$seller->id]);
        for ($i=0;$i<16;$i++) CrmCaptureEvent::create(['asset_id'=>$asset->id,'request_id'=>(string)Str::uuid(),'kind'=>'crm.form_submitted','payload_hash'=>str_repeat('a',64),'client_id'=>$person->id,'data'=>['question'=>'Respuesta '.$i],'field_snapshot'=>[['key'=>'question','label'=>'Tu consulta','type'=>'textarea']]]);
        CrmCaptureEvent::create(['asset_id'=>$asset->id,'request_id'=>(string)Str::uuid(),'kind'=>'crm.form_submitted','payload_hash'=>str_repeat('b',64),'client_id'=>$other->id,'data'=>['question'=>'No mostrar al otro vendedor'],'field_snapshot'=>[]]);
        $url=route('crm.capture.client-responses',$person);
        $this->getJson($url)->assertUnauthorized();$this->actingAs($person)->get($url)->assertForbidden();
        $page=$this->actingAs($seller)->get($url)->assertOk()->assertSee('Tu consulta')->assertSee('Respuesta 15')->assertDontSee('No mostrar al otro vendedor')->assertDontSee('Respuesta 0<',false);
        $this->assertSame(16,$page->viewData('events')->total());$this->assertCount(15,$page->viewData('events'));
        $this->get($url.'?page=2')->assertOk()->assertSee('Respuesta 0');$this->get(route('crm.capture.client-responses',$other))->assertForbidden();
        $unassigned=User::factory()->create()->syncRoles('Ventas')->givePermissionTo($permission);$this->actingAs($unassigned)->get($url)->assertForbidden();
        $this->actingAs($this->admin)->get($url)->assertOk();
        if ($folder=getenv('SEFAR_EMAIL_CAPTURE_DIR')) {
            file_put_contents($folder.'/crm-form-responses.html','<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="file:///'.str_replace('\\','/',public_path('css/sefar.css')).'"><div style="max-width:1100px;margin:25px auto;padding:18px">'.view('crm.capture.partials.contact-responses',['events'=>$page->viewData('events')])->render().'</div>');
        }
    }
    public function test_lead_forms_are_prefilled_and_attached_to_the_existing_lead_even_with_a_corrected_email(): void
    {
        $asset=$this->asset();$lead=Lead::create(['nombre'=>'Ana interesada','email'=>'lead@correo.invalid','telefono'=>'+58 412 1234567','estado'=>Lead::STATUS_OPEN,'etapa'=>Lead::STAGE_NEW,'user_id'=>$this->admin->id]);
        $url=$this->personalUrl($asset,$lead);$page=$this->get($url)->assertOk()->assertSee('value="Ana interesada"',false)->assertSee('value="lead@correo.invalid"',false);
        $this->postJson($this->formAction($page->getContent()),['request_id'=>(string)Str::uuid(),'answers'=>['name'=>'Ana','email'=>'edited-lead@correo.invalid','interest'=>'España']])->assertOk();
        $this->assertSame($lead->id,CrmCaptureEvent::sole()->lead_id);$this->assertSame(1,Lead::count());$this->assertSame('lead@correo.invalid',$lead->fresh()->email);
    }
    public function test_email_selector_only_lists_published_working_resources_and_never_executes_automations(): void
    {
        $form=$this->asset();$cta=$this->asset('cta');$draft=$this->asset();$draft->update(['is_active'=>false]);
        $broken=$this->asset('cta');$broken->update(['form_id'=>$draft->id]);
        $this->getJson(route('crm.capture.email-options'))->assertUnauthorized();
        $client=User::factory()->create()->syncRoles('Cliente');$this->actingAs($client)->getJson(route('crm.capture.email-options'))->assertForbidden();
        $seller=User::factory()->create()->syncRoles('Ventas');
        $data=$this->actingAs($seller)->getJson(route('crm.capture.email-options'))->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$form->slug,$cta->slug],array_column($data,'slug'));
        $this->assertStringContainsString('data-sefar-capture=',$data[0]['html']);$this->assertStringNotContainsString('<iframe',$data[0]['html']);
        $this->getJson(route('crm.capture.email-options',['type'=>'form','q'=>'Contacto']))->assertOk()->assertJsonCount(1,'data');
        $this->assertSame(0,CrmCaptureEvent::count());$this->assertSame(0,AutomationRun::count());
    }
    public function test_shared_mail_rendering_expands_selected_forms_and_preserves_text_attachments_and_valid_html(): void
    {
        $asset=$this->asset();$blocks=app(\App\Services\EmailCaptureBlocks::class);$token=$blocks->token($asset->slug);
        $email=(new \Symfony\Component\Mime\Email)->from('app@correo.invalid')->to('represented@correo.invalid')->subject('Su siguiente paso')
            ->html('<p>Antes del formulario.</p><p>'.$token.'</p><p>Después del formulario.</p>')->text('Su siguiente paso: '.$token)->attach('PDF','propuesta.pdf','application/pdf');
        $listener=new \App\Listeners\ApplyAppEmailTemplate;$listener->handle(new \Illuminate\Mail\Events\MessageSending($email));
        $listener->handle(new \Illuminate\Mail\Events\MessageSending($email));
        $this->assertStringContainsString('sefar-email-capture',$email->getHtmlBody());$this->assertStringContainsString(route('crm.capture.public',$asset->slug),$email->getHtmlBody());
        $this->assertStringContainsString('Antes del formulario.',$email->getHtmlBody());$this->assertStringContainsString('Después del formulario.',$email->getHtmlBody());
        $this->assertStringNotContainsString('[[sefar-capture:',$email->getHtmlBody());$this->assertStringNotContainsString('<form',$email->getHtmlBody());
        $this->assertStringContainsString(route('crm.capture.public',$asset->slug),$email->getTextBody());$this->assertStringNotContainsString('[[sefar-capture:',$email->getTextBody());
        $this->assertSame('propuesta.pdf',$email->getAttachments()[0]->getFilename());
        $dom=new \DOMDocument;@$dom->loadHTML($email->getHtmlBody());$xpath=new \DOMXPath($dom);
        $this->assertSame(1,$xpath->query('//table[contains(@class,"sefar-email-capture")]')->length);$this->assertSame(0,$xpath->query('//p/table')->length);
        $this->assertSame(0,CrmCaptureEvent::count());$this->assertSame(0,AutomationRun::count());
        if ($folder=getenv('SEFAR_EMAIL_CAPTURE_DIR')) {
            if (!is_dir($folder)) mkdir($folder,0777,true);file_put_contents($folder.'/email.html',$email->getHtmlBody());
        }
    }
    public function test_saved_campaign_blocks_remain_editable_and_keep_click_tracking_and_plain_text_links(): void
    {
        $asset=$this->asset('cta');$renderer=app(\App\Services\MarketingEmailRenderer::class);
        $source='<div data-sefar-capture="'.$asset->slug.'"><p>Vista anterior</p></div>';
        $saved=$renderer->sanitize($source);$this->assertStringContainsString('data-sefar-capture=',$saved);
        $campaign=new \App\Models\MarketingCampaign(['subject'=>'Hola {{first_name}}','body_html'=>$saved,'body_text'=>'Una comunicación de Sefar.']);
        $recipient=new \App\Models\MarketingCampaignRecipient(['email'=>'ana@correo.invalid','first_name'=>'Ana','tracking_token'=>'capture-email-test']);$recipient->setAttribute('attributes',[]);
        $result=$renderer->render($campaign,$recipient);
        $this->assertStringContainsString('sefar-email-capture',$result['html']);$this->assertStringNotContainsString('Vista anterior',$result['html']);
        $this->assertStringContainsString('/email/t/capture-email-test/click/',$result['html']);$this->assertStringContainsString(route('crm.capture.public',$asset->slug),$result['text']);
        $mail=(new \Symfony\Component\Mime\Email)->html($result['html'])->text($result['text']);(new \App\Listeners\ApplyAppEmailTemplate)->handle(new \Illuminate\Mail\Events\MessageSending($mail));
        $this->assertStringContainsString('/email/t/capture-email-test/click/',$mail->getHtmlBody());
        $asset->update(['title'=>'Título actualizado']);$this->assertStringContainsString('Título actualizado',$renderer->preview('Prueba',$saved,null,$recipient)['html']);
        $asset->update(['is_active'=>false]);$this->assertStringNotContainsString('sefar-email-capture',$renderer->render($campaign,$recipient)['html']);
        $this->assertSame(0,CrmCaptureEvent::count());$this->assertSame(0,AutomationRun::count());
    }
    public function test_quote_email_preview_expands_capture_blocks_without_escaping_titles_or_leaving_editor_tokens(): void
    {
        $asset=$this->asset();$token=app(\App\Services\EmailCaptureBlocks::class)->token($asset->slug);
        $data=['recipient'=>'María','service_name'=>'España','number'=>'COT-2026-000001','total'=>100,'currency'=>'EUR'];
        $blocks=app(\App\Services\CrmQuoteEmail::class)->blocks('Respetada {{nombre}},'."\n\n".$token."\n\nGracias por escribirnos.",$data);
        $this->assertSame('capture',$blocks[1]['type']);$this->assertStringContainsString(route('crm.capture.public',$asset->slug),(string)$blocks[1]['html']);
        $this->assertStringNotContainsString('[[sefar-capture:',(string)$blocks[1]['html']);$this->assertStringContainsString('María',(string)$blocks[0]['html']);
    }
    public function test_cos_template_and_saved_visual_editor_keep_the_selected_resource_after_reload(): void
    {
        $this->artisan('migrate',['--path'=>['database/migrations/2026_12_02_150100_create_cos_status_email_templates_table.php',
            'database/migrations/2026_09_29_120000_create_marketing_campaign_tables.php']])->assertSuccessful();
        $asset=$this->asset();$html='<p>Hola {{first_name}}</p><div data-sefar-capture="'.$asset->slug.'"><p>Vista del recurso</p></div>';
        \App\Models\CosStatusEmailTemplate::create(['scope_key'=>'default','subject'=>'Hola {{first_name}}','body_html'=>$html,'body_text'=>'Su proceso está actualizado.','enabled'=>true]);
        $rendered=app(\App\Services\CosStatusEmailTemplates::class)->render($this->admin,['status_name'=>'En revisión'],null);
        $this->assertStringContainsString('sefar-email-capture',$rendered['html']);$this->assertStringContainsString('Alejandro',$rendered['html']);
        $this->assertStringContainsString(route('crm.capture.public',$asset->slug),$rendered['text']);
        $template=\App\Models\MarketingTemplate::create(['name'=>'Plantilla con formulario','subject'=>'Su próximo paso','body_html'=>$html]);
        $this->actingAs($this->admin)->get(route('marketing.templates.edit',$template))->assertOk()->assertSee('Insertar formulario o CTA')->assertSee('data-sefar-capture',false);
        $this->put(route('marketing.templates.update',$template),['name'=>$template->name,'subject'=>'Nuevo asunto','body_html'=>$html])->assertSessionHasNoErrors();
        $this->assertStringContainsString('data-sefar-capture=',$template->fresh()->body_html);
        $this->assertStringContainsString(app(\App\Services\EmailCaptureBlocks::class)->token($asset->slug),$template->fresh()->body_text);
        $asset->update(['is_active'=>false]);
        $campaign=new \App\Models\MarketingCampaign(['subject'=>'Prueba','body_html'=>$template->fresh()->body_html,'body_text'=>$template->fresh()->body_text]);
        $recipient=new \App\Models\MarketingCampaignRecipient(['email'=>'test@correo.invalid','tracking_token'=>'paused-capture']);$recipient->setAttribute('attributes',[]);
        $this->assertStringNotContainsString(route('crm.capture.public',$asset->slug),app(\App\Services\MarketingEmailRenderer::class)->render($campaign,$recipient)['text']);
        $asset->update(['is_active'=>true]);
        if ($folder=getenv('SEFAR_EMAIL_CAPTURE_DIR')) {
            if (!is_dir($folder)) mkdir($folder,0777,true);
            $cta=$this->asset('cta');$cta->update(['name'=>'Solicitar asesoría','title'=>'Consulta tus posibilidades','button'=>'Solicitar orientación']);
            $assets=$this->getJson(route('crm.capture.email-options'))->json('data');
            file_put_contents($folder.'/catalog.json',json_encode(['data'=>$assets],JSON_UNESCAPED_UNICODE));
            $page=$this->get(route('marketing.templates.edit',$template))->getContent();
            $page=preg_replace_callback('~https?://[^/"\s]+/((?:css|js|vendor|img|fonts)/[^"\s<>]*)~',fn ($m)=>'file:///'.str_replace('\\','/',public_path()).'/'.$m[1],$page);
            file_put_contents($folder.'/editor.html',$page);
        }
    }
    public function test_public_form_creates_one_lead_and_queues_matching_automation_once_without_creating_users(): void
    {
        $asset=$this->asset();$rule=AutomationRule::create(['name'=>'Aviso de formulario','entity_type'=>'global','trigger_type'=>'event','trigger_event'=>'crm.form_submitted','is_active'=>true,
            'conditions'=>['all'=>[['path'=>'capture.id','operator'=>'equals','value'=>$asset->id],['path'=>'capture.data.interest','operator'=>'equals','value'=>'España']]]]);
        $rule->actions()->create(['action_type'=>'notify_user','config'=>['recipient'=>'owner','title'=>'Nuevo interesado','body'=>'Revisa la solicitud.','send_email'=>false],'is_active'=>true,'delay_minutes'=>0]);
        $count=User::count();$payload=['request_id'=>(string)Str::uuid(),'answers'=>['name'=>'María Pérez','email'=>'maria@correo.invalid','interest'=>'España']];
        $this->postJson($this->submitUrl($asset),$payload)->assertOk();$this->postJson($this->submitUrl($asset),$payload)->assertOk();
        $this->assertSame($count,User::count());$this->assertSame(1,Lead::count());$this->assertSame($this->admin->id,Lead::sole()->user_id);
        $event=CrmCaptureEvent::sole();$this->assertSame('España',$event->data['interest']);$this->assertStringNotContainsString('maria@correo.invalid',$event->getRawOriginal('data'));
        $this->assertSame(1,AutomationRun::count());$this->assertSame($asset->id,data_get(AutomationRun::sole()->context,'capture.id'));
        $stats=app(AutomationEngine::class)->processDueRuns();$this->assertSame(1,$stats['completed']);Notification::assertSentTo($this->admin,\App\Notifications\ClientAppNotification::class);
        Mail::assertNothingOutgoing();Http::assertNothingSent();
        $payload['answers']['name']='Otro nombre';$this->postJson($this->submitUrl($asset),$payload)->assertConflict();
    }
    public function test_existing_represented_contact_is_linked_without_overwriting_data_and_global_rules_also_match(): void
    {
        $asset=$this->asset();$person=User::factory()->create(['email'=>'known@correo.invalid','name'=>'Nombre original'])->syncRoles('Cliente');
        $rule=AutomationRule::create(['name'=>'Global','entity_type'=>'global','trigger_type'=>'event','trigger_event'=>'crm.form_submitted','is_active'=>true]);
        $rule->actions()->create(['action_type'=>'notify_user','config'=>['recipient'=>'user','user_id'=>$this->admin->id],'is_active'=>true,'delay_minutes'=>0]);
        $this->postJson($this->submitUrl($asset),['request_id'=>(string)Str::uuid(),'answers'=>['name'=>'Nombre público','email'=>$person->email,'interest'=>'Portugal']])->assertOk();
        $this->assertSame($person->id,CrmCaptureEvent::sole()->client_id);$this->assertSame('Nombre original',$person->fresh()->name);$this->assertSame(0,Lead::count());$this->assertSame(1,AutomationRun::count());
    }
    public function test_cta_only_triggers_on_explicit_click_and_rejects_unsigned_or_replayed_changed_requests(): void
    {
        $cta=$this->asset('cta');
        $rule=AutomationRule::create(['name'=>'Aviso de CTA','entity_type'=>'global','trigger_type'=>'event','trigger_event'=>'crm.cta_clicked','is_active'=>true]);
        $rule->actions()->create(['action_type'=>'notify_user','config'=>['recipient'=>'owner','title'=>'CTA ejecutado','body'=>'Revisa la actividad.'],'is_active'=>true,'delay_minutes'=>0]);
        $this->get(route('crm.capture.public',$cta->slug))->assertOk()->assertSee('Enviar');$this->assertSame(0,CrmCaptureEvent::count());$this->assertSame(0,AutomationRun::count());
        $this->postJson(route('crm.capture.submit',$cta->slug),['request_id'=>(string)Str::uuid()])->assertForbidden();
        $payload=['request_id'=>(string)Str::uuid()];$this->post($this->submitUrl($cta),$payload)->assertRedirect('https://sefaruniversal.com/');$this->post($this->submitUrl($cta),$payload)->assertRedirect();$this->assertSame(1,CrmCaptureEvent::count());$this->assertSame(1,AutomationRun::count());
        $stats=app(AutomationEngine::class)->processDueRuns();$this->assertSame(1,$stats['completed']);
        $cta->update(['is_active'=>false]);$this->get(route('crm.capture.public',$cta->slug))->assertNotFound();
    }
    public function test_form_validation_and_admin_editor_do_not_expose_submissions_to_public_or_sales_users(): void
    {
        $asset=$this->asset();$this->postJson($this->submitUrl($asset),['request_id'=>(string)Str::uuid(),'answers'=>['name'=>'A','email'=>'bad','interest'=>'Otro']])->assertUnprocessable();
        $this->assertSame(0,CrmCaptureEvent::count());$this->getJson(route('crm.capture.responses',$asset))->assertUnauthorized();
        $seller=User::factory()->create()->syncRoles('Ventas');$this->actingAs($seller)->get(route('crm.capture.edit',$asset))->assertForbidden();
        $this->actingAs($this->admin)->get(route('crm.capture.edit',$asset))->assertOk()->assertSee('Crear automatización')->assertSee('Código para insertar');
        $this->get(route('crm.capture.create',['type'=>'cta']))->assertOk();
        $this->postJson(route('crm.capture.store'),['type'=>'cta','name'=>'Malo','title'=>'Test','button'=>'Ir','target_url'=>'javascript:alert(1)'])->assertUnprocessable();
    }
    public function test_editable_form_and_cta_are_saved_as_drafts_and_visual_automation_starts_with_the_correct_event(): void
    {
        $fields=[['key'=>'email','type'=>'email','label'=>'Tu correo','required'=>true],['key'=>'question','type'=>'textarea','label'=>'¿En qué podemos ayudarte?','required'=>false]];
        $this->actingAs($this->admin)->post(route('crm.capture.store'),['type'=>'form','name'=>'Formulario de prueba','title'=>'Hablemos','button'=>'Enviar mi consulta','fields_json'=>json_encode($fields)])->assertSessionHasNoErrors();
        $asset=CrmCaptureAsset::sole();$this->assertFalse($asset->is_active);$this->assertSame($fields,$asset->fields);
        $this->get(route('crm.capture.public',$asset->slug))->assertNotFound();
        $page=$this->get(route('automations.create',['event'=>'crm.form_submitted','asset'=>$asset->id]))->assertOk();
        $this->assertSame('crm.form_submitted',$page->viewData('rule')->trigger_event);
        $this->assertSame($asset->id,data_get($page->viewData('rule')->conditions,'all.0.value'));
        $this->assertSame($asset->id,data_get(json_decode($page->viewData('conditionsJson'),true),'all.0.value'));
        if ($folder=getenv('SEFAR_CRM_CAPTURE_DIR')) {
            if (!is_dir($folder)) mkdir($folder,0777,true);
            $local=function ($html) {
                $html=preg_replace('~<script\b[^>]*src="https?://[^\"]*"[^>]*>.*?</script>~si','',$html);
                return preg_replace_callback('~https?://[^/"\s]+/((?:css|js|vendor|img|fonts)/[^"\s<>]*)~',fn ($m)=>'file:///'.str_replace('\\','/',public_path()).'/'.$m[1],$html);
            };
            file_put_contents($folder.'/form-builder.html',$local($this->get(route('crm.capture.edit',$asset))->getContent()));
            file_put_contents($folder.'/automation.html',$local($page->getContent()));
            $asset->update(['is_active'=>true]);file_put_contents($folder.'/public-form.html',$local($this->get(route('crm.capture.public',$asset->slug))->getContent()));
            $cta=$this->asset('cta');file_put_contents($folder.'/public-cta.html',$local($this->get(route('crm.capture.public',$cta->slug))->getContent()));
            file_put_contents($folder.'/cta-builder.html',$local($this->get(route('crm.capture.edit',$cta))->getContent()));
        }
    }
}
