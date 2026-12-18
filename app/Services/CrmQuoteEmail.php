<?php

namespace App\Services;

use Illuminate\Support\HtmlString;

class CrmQuoteEmail
{
    public function data(array $snapshot, bool $followup = false, ?\App\Support\CrmCaptureRecipient $recipient=null): array
    {
        $portugal = ($snapshot['content']['layout'] ?? '') === 'audit_portugal';
        $sefardi = CrmQuoteSefardiOffer::usesDesign($snapshot['content'] ?? []);
        $body = $followup
            ? 'Respetado/a {{nombre}},'."\n\n".'Hace unos días le enviamos su presupuesto de **{{servicio}}**. ¿Ha podido revisarlo? Queremos saber si desea continuar o necesita aclarar alguna duda.'
            : $snapshot['content']['email_body'];

        return [
            'snapshot' => $snapshot,
            'followup' => $followup,
            'blocks' => $this->blocks($body, $snapshot, $recipient),
            'hero' => [
                'path' => public_path('img/quotes/'.($sefardi ? 'naturaleza-sefardi.png' : ($portugal ? 'auditoria-portugal.png' : 'estrategia-juridica.jpeg'))),
                'alt' => $sefardi ? 'Documentos genealógicos y acreditación de origen sefardí' : ($portugal ? 'Revisión jurídica y documental de expedientes de nacionalidad' : 'Derecho Genealogista y defensa de la nacionalidad española'),
            ],
            'logoPath' => public_path('img/logo2.png'),
            'theme' => app(AppEmailTheme::class)->colors(),
        ];
    }

    public function blocks(string $body, array $snapshot, ?\App\Support\CrmCaptureRecipient $recipient=null): array
    {
        $blocks = [];
        foreach (preg_split('/\R\s*\R/u', trim($body)) as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') continue;
            if (preg_match('~^\[\[sefar-capture:[0-9a-f-]{36}\]\]$~i',$paragraph)) {
                $blocks[]=['type'=>'capture','html'=>new HtmlString(app(EmailCaptureBlocks::class)->html('<p>'.e($paragraph).'</p>',false,$recipient)),'items'=>[]];
                continue;
            }
            $lines = preg_split('/\R/u', $paragraph);
            $list = count(array_filter($lines, fn ($line) => preg_match('/^\s*[-*•]\s+/u', $line))) === count($lines);
            $type = match (true) {
                $list => 'list',
                (bool) preg_match('/^Fase\s+(?:[IVXLCDM]+|\d+)[.\s:·-]/ui', $paragraph) => 'phase',
                (bool) preg_match('/^#{1,3}\s+/u', $paragraph) => 'heading',
                (bool) preg_match('/^Respetad/ui', $paragraph) => 'greeting',
                str_starts_with($paragraph, '¿') && str_ends_with($paragraph, '?') => 'question',
                str_starts_with($paragraph, 'Con más de ') => 'authority',
                (bool) preg_match('/^(?:Atentamente|Equipo de Sefar Universal)/u', $paragraph) => 'signature',
                default => 'paragraph',
            };
            $text = preg_replace('/^#{1,3}\s+/u', '', $paragraph);
            $blocks[] = ['type' => $type, 'html' => $this->inline($text, $snapshot),
                'items' => $list ? array_map(fn ($line) => $this->inline(preg_replace('/^\s*[-*•]\s+/u', '', $line), $snapshot), $lines) : []];
        }

        return $blocks;
    }

    private function inline(string $text, array $snapshot): HtmlString
    {
        // Format editable text before inserting escaped personal data. Names cannot inject markup.
        $html = e($text);
        $html = preg_replace('/\*\*([^\r\n]+?)\*\*/u', '<strong>$1</strong>', $html);
        $html = preg_replace('/(?<!\*)\*([^*\r\n]+?)\*(?!\*)/u', '<em>$1</em>', $html);
        $html = str_replace('Dictamen de Evaluación Crítica Estratégica', '<strong>Dictamen de Evaluación Crítica Estratégica</strong>', $html);
        $html = strtr($html, [
            '{{nombre}}' => e($snapshot['recipient']), '{{servicio}}' => e($snapshot['service_name']),
            '{{numero}}' => e($snapshot['number']),
            '{{total}}' => e(format_money((float) $snapshot['total'], 2, ',', '.').' '.$snapshot['currency']),
        ]);

        return new HtmlString(nl2br($html));
    }
}
