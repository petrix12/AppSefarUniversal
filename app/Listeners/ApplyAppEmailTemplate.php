<?php

namespace App\Listeners;

use App\Services\AppEmailTheme;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\HtmlString;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

class ApplyAppEmailTemplate
{
    public function handle(MessageSending $event): void
    {
        $html = $event->message->getHtmlBody();
        $captures=app(\App\Services\EmailCaptureBlocks::class);
        $originalHtml=$html ?? '';
        $recipient=$captures->hasReferences($originalHtml.' '.($event->message->getTextBody() ?? ''))
            ? app(\App\Services\CrmCaptureLinks::class)->forMessage($event->message) : null;
        if ($html) $html=$captures->html($html,false,$recipient);
        if ($event->message->getTextBody()!==null) $event->message->text($captures->text($event->message->getTextBody(),$originalHtml,$recipient));
        elseif ($originalHtml!==$html) $event->message->text(app(\App\Services\MarketingEmailRenderer::class)->plainText($originalHtml,true,$recipient));
        if (! $html || ! str_contains($html, 'data-sefar-email-template=')) {
            if (! $html) {
                $html = '<p>'.nl2br(e($event->message->getTextBody() ?? '')).'</p>';
            } elseif (preg_match('/<body\b[^>]*>(.*)<\/body>/is', $html, $body)) {
                $html = $body[1];
            }
            $html = view('mail.layouts.base', ['title' => $event->message->getSubject(), 'slot' => new HtmlString($html)])->render();
        }
        // The inliner recognizes media queries when a space follows @media.
        $html = preg_replace('/@media\s*\(/i', '@media (', $html);
        // Keep the plain-text alternative and all attachments untouched.
        $event->message->html((new CssToInlineStyles)->convert($html, app(AppEmailTheme::class)->css()));
    }
}
