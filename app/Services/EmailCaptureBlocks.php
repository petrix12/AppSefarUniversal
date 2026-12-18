<?php

namespace App\Services;

use App\Models\CrmCaptureAsset;
use App\Support\CrmCaptureRecipient;
use DOMDocument;
use DOMNode;
use DOMXPath;
use Illuminate\Support\Facades\Schema;

/** Shared email representation of published CRM forms and CTAs. Never records activity. */
class EmailCaptureBlocks
{
    private const UUID = '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}';
    private const TOKEN = '~\[\[sefar-capture:('.self::UUID.')\]\]~i';

    public function published()
    {
        return CrmCaptureAsset::where('is_active',true)->where(function ($q) {
            $q->where('type','form')->orWhere(fn ($cta)=>$cta->where('type','cta')->where(fn ($target)=>
                $target->where(fn ($url)=>$url->whereNull('form_id')->where('target_url','like','https://%'))
                    ->orWhereHas('form',fn ($form)=>$form->where('type','form')->where('is_active',true))));
        });
    }

    public function token(string $slug): string { return '[[sefar-capture:'.$slug.']]'; }

    public function hasReferences(string $content): bool
    {
        return (bool) (preg_match('~data-sefar-capture\s*=~i', $content) || preg_match(self::TOKEN, $content));
    }

    public function card(CrmCaptureAsset $asset, ?CrmCaptureRecipient $recipient=null): string
    {
        return view('mail.partials.capture-resource',['asset'=>$asset,'url'=>$this->url($asset,$recipient),
            'theme'=>app(AppEmailTheme::class)->colors()])->render();
    }

    public function html(string $html, bool|string $plainRepresentation=false, ?CrmCaptureRecipient $recipient=null): string
    {
        if (!preg_match('~data-sefar-capture\s*=~i',$html) && !preg_match(self::TOKEN,$html)) return $html;
        $source=$plainRepresentation==='source';
        $assets=$source?collect():$this->assets($html);
        $full=(bool)preg_match('~<(?:html|body)\b~i',$html);
        $document=$this->document($full?$html:'<!doctype html><html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>');
        $xpath=new DOMXPath($document);
        foreach (iterator_to_array($xpath->query('//*[@data-sefar-capture]')) as $node) {
            if (!$node->parentNode) continue;
            $slug=strtolower($node->getAttribute('data-sefar-capture'));
            if ($source) { $this->replace($node,preg_match('~^'.self::UUID.'$~i',$slug)?e($this->token($slug)):'');continue; }
            $asset=$assets->get($slug);
            $this->replace($node,$asset?($plainRepresentation?nl2br(e($this->plain($asset,$recipient))):$this->card($asset,$recipient)):'');
        }
        foreach (iterator_to_array($xpath->query('//text()[contains(., "[[sefar-capture:")]')) as $node) {
            if ($source) continue;
            if (!$node->parentNode || in_array(strtolower($node->parentNode->nodeName),['script','style'],true)) continue;
            $text=$node->nodeValue;
            if (!preg_match(self::TOKEN,$text)) continue;
            $isolated=preg_match(self::TOKEN,trim($text),$single) && trim($text)===$single[0]
                && in_array(strtolower($node->parentNode->nodeName),['p','div','span'],true)
                && $node->parentNode->childNodes->length===1;
            $replacement=preg_replace_callback(self::TOKEN,function ($match) use ($assets,$plainRepresentation,$isolated,$recipient) {
                $asset=$assets->get(strtolower($match[1]));
                if (!$asset) return '';
                if ($plainRepresentation) return nl2br(e($this->plain($asset,$recipient)));
                if ($isolated) return $this->card($asset,$recipient);
                return '<a class="sefar-email-action" href="'.e($this->url($asset,$recipient)).'" style="display:inline-block;padding:12px 20px;background:#093143;color:#fff;border-radius:8px;text-decoration:none;font-weight:bold;">'.e($asset->button).'</a>';
            },e($text));
            $this->replace($isolated?$node->parentNode:$node,$replacement);
        }
        if ($full) return $document->saveHTML();
        $body=$document->getElementsByTagName('body')->item(0);$output='';
        foreach ($body?->childNodes??[] as $node) $output.=$document->saveHTML($node);
        return $output;
    }

    public function text(string $text, string $originalHtml='', ?CrmCaptureRecipient $recipient=null): string
    {
        if (!preg_match('~data-sefar-capture\s*=~i',$originalHtml) && !preg_match(self::TOKEN,$text.' '.$originalHtml)) return $text;
        $assets=$this->assets($text.' '.$originalHtml);
        $text=preg_replace_callback(self::TOKEN,fn ($m)=>($asset=$assets->get(strtolower($m[1])))?$this->plain($asset,$recipient):'',$text);
        foreach ($assets as $asset) if (!str_contains($text,$this->url($asset,$recipient))) $text.="\n\n".$this->plain($asset,$recipient);
        return trim($text);
    }

    private function assets(string $content)
    {
        preg_match_all(self::TOKEN,$content,$tokens);
        preg_match_all('~data-sefar-capture\s*=\s*["\']('.self::UUID.')["\']~i',$content,$attributes);
        $slugs=array_slice(array_unique(array_map('strtolower',array_merge($tokens[1],$attributes[1]))),0,100);
        if (!$slugs || !Schema::hasTable('crm_capture_assets')) return collect();
        return $this->published()->whereIn('slug',$slugs)->get()->keyBy('slug');
    }

    private function url(CrmCaptureAsset $asset, ?CrmCaptureRecipient $recipient): string
    {
        return $recipient ? $recipient->url($asset) : route('crm.capture.public',$asset->slug);
    }
    private function plain(CrmCaptureAsset $asset, ?CrmCaptureRecipient $recipient=null): string
    {
        return trim(strip_tags($asset->title))."\n".trim(strip_tags($asset->button)).': '.$this->url($asset,$recipient);
    }
    private function document(string $html): DOMDocument
    {
        $document=new DOMDocument('1.0','UTF-8');$previous=libxml_use_internal_errors(true);
        try { $document->loadHTML($html,LIBXML_NONET); }
        finally { libxml_clear_errors();libxml_use_internal_errors($previous); }
        return $document;
    }
    private function replace(DOMNode $node,string $html): void
    {
        if ($html==='') { $node->parentNode->removeChild($node);return; }
        $fragment=$node->ownerDocument->createDocumentFragment();
        if ($html!=='') {
            $source=$this->document('<!doctype html><html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>');
            foreach (iterator_to_array($source->getElementsByTagName('body')->item(0)->childNodes) as $child) $fragment->appendChild($node->ownerDocument->importNode($child,true));
        }
        $node->parentNode->replaceChild($fragment,$node);
    }
}
