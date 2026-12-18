<?php
namespace App\Http\Controllers;
use App\Models\{CrmFollowup,Setting};
use App\Services\{CommunicationAccess,CrmFollowupPolicy,CrmFollowupService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class CrmFollowupController extends Controller
{
    public function listing(Request $request,CrmFollowupService $service,CrmFollowupPolicy $policy)
    {
        abort_unless(!$request->user()->hasRole('Cliente') && (app(CommunicationAccess::class)->allowed($request->user()) || $policy->interested($request->user())),403);
        abort_unless($service->ready(),503,'Aplica la migración de seguimientos internos.');
        $query=CrmFollowup::with('client:id,name','lead:id,nombre','owner:id,name');
        $query->where(fn($q)=>$q->whereNull('client_id')->orWhereHas('client',fn($client)=>app(\App\Services\ClientRestrictionService::class)->scopeVisible($client,$request->user())));
        if (!app(CommunicationAccess::class)->administrator($request->user())) $query->where(function($q) use ($request,$policy) {
            $q->whereHas('client',fn($c)=>$c->where('owner_id',$request->user()->id))->orWhereHas('lead',fn($c)=>$c->where('user_id',$request->user()->id));
            if ($policy->interested($request->user())) $q->orWhereHas('recipients',fn($r)=>$r->where('user_id',$request->user()->id));
        });
        return response()->view('communications.followups.index',['followups'=>$query->latest()->paginate(25)])->header('Cache-Control','private, no-store');
    }

    public function show(Request $request,CrmFollowup $followup,CrmFollowupService $service)
    {
        abort_unless($service->canView($request->user(),$followup),403);
        if ($followup->client) app(\App\Services\ClientRestrictionService::class)->assertReadable($followup->client,$request->user());
        $relations=['owner','recipients.user'];
        if (Schema::hasTable('tasks')) $relations[]='task';
        if (Schema::hasTable('app_mail_logs')) $relations[]='recipients.mailLog';
        if (Schema::hasTable('notifications')) $relations[]='recipients.notification';
        $followup->load($relations);
        return response()->view('communications.followups.show',['followup'=>$followup,'source'=>$service->readableSource($followup),
            'isAdministrator'=>app(CommunicationAccess::class)->administrator($request->user())])->header('Cache-Control','private, no-store');
    }

    public function settings(Request $request,CrmFollowupPolicy $policy)
    {
        abort_unless(app(CommunicationAccess::class)->administrator($request->user()),403);
        $data=$request->validate(['events'=>'nullable|array|max:3','events.*'=>'required|in:email,form,quote|distinct',
            'interested_emails'=>'nullable|string|max:10000','email_interested'=>'required|boolean','due_days'=>'required|integer|min:0|max:30']);
        $data['events']=$data['events']??[];$data['interested_emails']=$policy->addresses($data['interested_emails']??'');
        Setting::set('communications.followup_policy',json_encode($data,JSON_THROW_ON_ERROR));
        Setting::set('communications.followup_updated_by',(string)$request->user()->id);
        return back()->with('success','Interesados y tareas de seguimiento actualizados.');
    }
}
