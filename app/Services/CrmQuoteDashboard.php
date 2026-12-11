<?php

namespace App\Services;

use App\Models\{CrmQuote, CrmQuoteDelivery, CrmQuotePaymentOrder, CrmQuoteProfile};
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class CrmQuoteDashboard
{
    public const FOCUSES = ['all'=>'Todos los presupuestos','sent'=>'Enviados','delivered'=>'Entregados','undelivered'=>'Correos no entregados','responded'=>'Con respuesta','attention'=>'Necesitan atención','visited'=>'Propuestas visitadas',
        'with_payments'=>'Con pagos confirmados','fully_paid'=>'Pagados completos','followup_due'=>'Recordatorios vencidos',
        'viewed'=>'Propuesta visitada sin respuesta','partially_paid'=>'Con abonos pendientes','mail_issue'=>'Incidencias de correo',
        'payment_issue'=>'Pagos por comprobar','expired'=>'Propuestas vencidas'];

    public function build(array $filters): array
    {
        $today=now('America/Caracas')->toDateString();
        $base=CrmQuote::query();
        if (!empty($filters['from'])) $base->where('crm_quotes.created_at','>=',CarbonImmutable::parse($filters['from'],'America/Caracas')->startOfDay()->setTimezone(config('app.timezone')));
        if (!empty($filters['to'])) $base->where('crm_quotes.created_at','<=',CarbonImmutable::parse($filters['to'],'America/Caracas')->endOfDay()->setTimezone(config('app.timezone')));
        if (!empty($filters['servicio_id'])) $base->where('crm_quotes.servicio_id',$filters['servicio_id']);
        if (!empty($filters['currency'])) $base->where('crm_quotes.currency',$filters['currency']);
        if (!empty($filters['q'])) {
            $term='%'.$filters['q'].'%';
            $base->where(fn ($q)=>$q->where('quote_number','like',$term)->orWhere('title','like',$term)
                ->orWhereHas('client',fn ($c)=>$c->where('name','like',$term)->orWhere('email','like',$term))
                ->orWhereHas('lead',fn ($c)=>$c->where('nombre','like',$term)->orWhere('email','like',$term)));
        }
        $ids=(clone $base)->select('crm_quotes.id');
        $current=CrmQuoteDelivery::query()->join('crm_quote_profiles as dashboard_profile',function ($join) {
            $join->on('dashboard_profile.crm_quote_id','=','crm_quote_deliveries.crm_quote_id')
                ->on('dashboard_profile.revision','=','crm_quote_deliveries.revision');
        })->whereIn('crm_quote_deliveries.crm_quote_id',clone $ids);
        $sent=(clone $current)->where('crm_quote_deliveries.status','sent');
        $sentIds=(clone $sent)->select('crm_quote_deliveries.crm_quote_id');
        $viewedIds=(clone $sent)->whereNotNull('viewed_at')->select('crm_quote_deliveries.crm_quote_id');
        $activity=(clone $sent)->selectRaw('COUNT(DISTINCT crm_quote_deliveries.crm_quote_id) AS sent,
            COUNT(DISTINCT CASE WHEN opened_at IS NOT NULL THEN crm_quote_deliveries.crm_quote_id END) AS opened,
            COUNT(DISTINCT CASE WHEN viewed_at IS NOT NULL THEN crm_quote_deliveries.crm_quote_id END) AS viewed,
            COUNT(DISTINCT CASE WHEN pdf_downloaded_at IS NOT NULL THEN crm_quote_deliveries.crm_quote_id END) AS downloaded')->first();
        $active=(clone $base)->whereIn('crm_quotes.status',['sent','accepted','partially_paid'])
            ->where(fn ($q)=>$q->where('crm_quotes.status','partially_paid')->orWhereNull('valid_until')->orWhere('valid_until','>=',$today));
        $awaiting=(clone $active)->where('crm_quotes.status','sent')->whereIn('crm_quotes.id',clone $sentIds)
            ->whereHas('profile',fn ($p)=>$p->whereNull('responded_at'));
        $scheduled=(clone $awaiting)->whereHas('profile',fn ($p)=>$p->where('followups_enabled',true)->whereNull('stopped_at')
            ->where('followup_count','<',config('crm_quotes.max_followups',3))->whereNotNull('next_followup_at'))
            ->whereDoesntHave('deliveries',fn ($d)=>$d->whereIn('status',['reserved','uncertain']));
        $due=(clone $scheduled)->whereHas('profile',fn ($p)=>$p->where('next_followup_at','<=',now()));
        $viewedAwaiting=(clone $awaiting)->whereIn('crm_quotes.id',clone $viewedIds);
        $deliveredIds=(clone $sent)->whereHas('mailLog',fn ($m)=>$m->whereNotNull('delivered_at')->where('status','delivered'))->select('crm_quote_deliveries.crm_quote_id');
        $mailIssueIds=(clone $current)->where(fn ($d)=>$d->where('crm_quote_deliveries.status','uncertain')
            ->orWhereHas('mailLog',fn ($m)=>$m->whereIn('status',['bounced','complained','failed'])))
            // A successful retry resolves that message, while its failed attempt remains in the history.
            ->whereNotExists(fn ($retry)=>$retry->selectRaw('1')->from('crm_quote_deliveries as successful_retry')
                ->whereColumn('successful_retry.crm_quote_id','crm_quote_deliveries.crm_quote_id')
                ->whereColumn('successful_retry.revision','crm_quote_deliveries.revision')
                ->whereColumn('successful_retry.kind','crm_quote_deliveries.kind')
                ->whereColumn('successful_retry.sequence','crm_quote_deliveries.sequence')
                ->whereColumn('successful_retry.id','>','crm_quote_deliveries.id')->where('successful_retry.status','sent'))
            ->select('crm_quote_deliveries.crm_quote_id');
        $undeliveredIds=(clone $mailIssueIds)->where(fn ($d)=>$d->where('crm_quote_deliveries.status','failed')
            ->orWhereHas('mailLog',fn ($m)=>$m->where('status','bounced')->orWhere(fn ($denied)=>$denied->where('provider','ses')
                ->where('status','failed')->whereIn('error_code',['AccessDenied','AccessDeniedException'])
                ->whereNull('provider_message_id')->whereNull('accepted_at')->whereNull('delivered_at'))));
        $paymentIssueIds=CrmQuotePaymentOrder::whereIn('crm_quote_id',clone $ids)->where(fn ($p)=>$p->where('status','uncertain')
            ->orWhere(fn ($p)=>$p->whereIn('status',['creating','canceling'])->where(fn ($p)=>$p->whereNull('leased_until')->orWhere('leased_until','<',now()))))
            ->select('crm_quote_id');
        $expired=(clone $base)->where(fn ($q)=>$q->where('crm_quotes.status','expired')->orWhere(fn ($q)=>$q
            ->whereIn('crm_quotes.status',['draft','sent','accepted'])->where('valid_until','<',$today)));
        $attention=(clone $base)->where(fn ($q)=>$q->whereIn('crm_quotes.id',(clone $due)->select('crm_quotes.id'))
            ->orWhereIn('crm_quotes.id',(clone $viewedAwaiting)->select('crm_quotes.id'))
            ->orWhereIn('crm_quotes.id',clone $mailIssueIds)->orWhereIn('crm_quotes.id',clone $paymentIssueIds));
        $paid=CrmQuotePaymentOrder::where('status','paid')->select('crm_quote_id')->selectRaw('SUM(amount) AS paid_amount')->groupBy('crm_quote_id');
        $money=(clone $base)->leftJoinSub($paid,'dashboard_paid',fn ($join)=>$join->on('dashboard_paid.crm_quote_id','=','crm_quotes.id'))
            ->select('crm_quotes.currency')->selectRaw('SUM(crm_quotes.total) AS quoted, SUM(COALESCE(dashboard_paid.paid_amount,0)) AS collected')
            ->selectRaw("SUM(CASE WHEN crm_quotes.status IN ('sent','accepted','partially_paid') AND (crm_quotes.status = 'partially_paid' OR valid_until IS NULL OR valid_until >= ?) THEN CASE WHEN crm_quotes.total > COALESCE(dashboard_paid.paid_amount,0) THEN crm_quotes.total - COALESCE(dashboard_paid.paid_amount,0) ELSE 0 END ELSE 0 END) AS balance",[$today])
            ->groupBy('crm_quotes.currency')->orderBy('crm_quotes.currency')->get();
        $stages=(clone $base)->selectRaw("CASE WHEN valid_until < ? AND status IN ('draft','sent','accepted') THEN 'expired' ELSE status END AS stage, COUNT(*) AS total",[$today])
            ->groupBy('stage')->pluck('total','stage')->all();
        $hasPayments=(clone $base)->whereHas('paymentOrders',fn ($p)=>$p->where('status','paid'));
        $paidQuotes=(clone $hasPayments)->count();
        $fullyPaid=CrmQuotePaymentOrder::where('status','paid')->select('crm_quote_id')
            ->selectRaw('SUM(ROUND(amount * 100)) AS paid_cents')->groupBy('crm_quote_id');
        $fullyPaidQuotes=(clone $base)->joinSub($fullyPaid,'dashboard_fully_paid',fn ($join)=>$join->on('dashboard_fully_paid.crm_quote_id','=','crm_quotes.id'))
            ->where('crm_quotes.status','paid')->whereRaw('dashboard_fully_paid.paid_cents >= ROUND(crm_quotes.total * 100)');
        $stats=['total'=>(clone $base)->count(),'sent'=>(int)$activity->sent,'opened'=>(int)$activity->opened,'viewed'=>(int)$activity->viewed,
            'delivered'=>(clone $base)->whereIn('crm_quotes.id',clone $deliveredIds)->count(),
            'undelivered'=>(clone $base)->whereIn('crm_quotes.id',clone $undeliveredIds)->count(),
            'downloaded'=>(int)$activity->downloaded,'responded'=>(clone $base)->whereHas('profile',fn ($p)=>$p->whereNotNull('responded_at'))->count(),
            'with_payments'=>$paidQuotes,'fully_paid'=>$fullyPaidQuotes->count(),'awaiting'=>(clone $awaiting)->count(),'due'=>(clone $due)->count(),'attention'=>(clone $attention)->count(),
            'mail_issues'=>(clone $base)->whereIn('crm_quotes.id',clone $mailIssueIds)->count(),
            'payment_issues'=>(clone $base)->whereIn('crm_quotes.id',clone $paymentIssueIds)->count()];
        $focus=$filters['focus']??'all';
        $table=match ($focus) {
            'sent'=>(clone $base)->whereIn('crm_quotes.id',clone $sentIds),
            'delivered'=>(clone $base)->whereIn('crm_quotes.id',clone $deliveredIds),
            'undelivered'=>(clone $base)->whereIn('crm_quotes.id',clone $undeliveredIds),
            'responded'=>(clone $base)->whereHas('profile',fn ($p)=>$p->whereNotNull('responded_at')),
            'attention'=>clone $attention,'followup_due'=>clone $due,'viewed'=>clone $viewedAwaiting,
            'visited'=>(clone $base)->whereIn('crm_quotes.id',clone $viewedIds),'with_payments'=>clone $hasPayments,'fully_paid'=>clone $fullyPaidQuotes,
            'partially_paid'=>(clone $base)->where('crm_quotes.status','partially_paid'),
            'mail_issue'=>(clone $base)->whereIn('crm_quotes.id',clone $mailIssueIds),
            'payment_issue'=>(clone $base)->whereIn('crm_quotes.id',clone $paymentIssueIds),'expired'=>clone $expired,
            default=>clone $base,
        };
        $eager=['client:id,name,email','lead:id,nombre,email','servicio:id,nombre','profile','latestSentDelivery.mailLog'];
        $perQuote=(clone $sent)->select('crm_quote_deliveries.crm_quote_id')
            ->selectRaw('MAX(opened_at) AS last_opened_at, MAX(viewed_at) AS last_viewed_at, MAX(pdf_downloaded_at) AS last_downloaded_at')->groupBy('crm_quote_deliveries.crm_quote_id');
        $quotes=$table->leftJoinSub($perQuote,'dashboard_activity',fn ($join)=>$join->on('dashboard_activity.crm_quote_id','=','crm_quotes.id'))
            ->select('crm_quotes.*','dashboard_activity.last_opened_at','dashboard_activity.last_viewed_at','dashboard_activity.last_downloaded_at')
            ->with($eager)->withSum(['paymentOrders as confirmed_amount'=>fn ($p)=>$p->where('status','paid')],'amount')
            ->latest('crm_quotes.updated_at')->orderByDesc('crm_quotes.id')->paginate(20)->withQueryString();
        $visible=$quotes->getCollection()->modelKeys();
        $mailIssues=(clone $mailIssueIds)->whereIn('crm_quote_deliveries.crm_quote_id',$visible)->pluck('crm_quote_deliveries.crm_quote_id')->all();
        $paymentIssues=(clone $paymentIssueIds)->whereIn('crm_quote_id',$visible)->pluck('crm_quote_id')->all();
        $quotes->getCollection()->each(function ($quote) use ($mailIssues,$paymentIssues) {
            $quote->setAttribute('has_mail_issue',in_array($quote->id,$mailIssues));
            $quote->setAttribute('has_payment_issue',in_array($quote->id,$paymentIssues));
        });
        $upcoming=(clone $scheduled)->with(['client:id,name','lead:id,nombre','profile'])
            ->orderBy(CrmQuoteProfile::select('next_followup_at')->whereColumn('crm_quote_id','crm_quotes.id')->limit(1))->limit(5)->get();

        return compact('stats','stages','money','quotes','upcoming','focus','today');
    }
}
