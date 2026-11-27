<?php
namespace App\Http\Controllers;
use App\Models\ManualBillingControl;
use App\Models\TenantSetting;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ManualBillingControlController extends Controller
{
 public function index(Request $request) {
  $businessId=currentBusinessId(); $branch=BranchInventory::activeBranch($businessId);
  abort_unless(TenantSetting::query()->where('business_id',$businessId)->value('manual_billing_control_enabled'),404);
  abort_unless(Permissions::userHas($request->user(),Permissions::MANUAL_BILLING_VIEW),403);
  $status=$request->query('status','pending');
  $controls=ManualBillingControl::query()->where('business_id',$businessId)->where('branch_id',$branch->id)->with(['sale:id,business_number,customer_name,status','items'])->when($status!=='all',fn($q)=>$q->where('status',$status))->latest()->paginate(25)->withQueryString();
  return Inertia::render('ManualBilling/Index',['controls'=>$controls,'filters'=>['status'=>$status],'branch'=>$branch->only(['id','name'])]);
 }
 public function resolve(Request $request, ManualBillingControl $control) {
  abort_unless((int)$control->business_id===currentBusinessId() && (int)$control->branch_id===(int)BranchInventory::activeBranch(currentBusinessId())->id,403);
  $data=$request->validate(['status'=>['required','in:confirmed,not_invoiced'],'reason'=>['nullable','string','max:2000']]);
  abort_unless(Permissions::userHas($request->user(),$data['status']==='confirmed'?Permissions::MANUAL_BILLING_CONFIRM:Permissions::MANUAL_BILLING_SKIP),403);
  app(\App\Services\ManualBillingControlService::class)->resolve($control,$data['status'],$data['reason']??null,$request->user()->id);
  return back()->with('success','Control actualizado.');
 }
}
