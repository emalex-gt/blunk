<?php
namespace App\Http\Controllers;
use App\Models\ManualBillingControl;
use App\Models\ManualBillingAdjustment;
use App\Models\ProductBranchStock;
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
 public function inventory(Request $request) {
  $businessId=currentBusinessId();$branch=BranchInventory::activeBranch($businessId);abort_unless(Permissions::userHas($request->user(),Permissions::MANUAL_BILLING_VIEW),403);
  $rows=ManualBillingControl::query()->where('business_id',$businessId)->where('branch_id',$branch->id)->with('items')->get()->flatMap(fn($c)=>$c->items->map(fn($i)=>['product_id'=>$i->product_id,'quantity'=>$i->quantity,'status'=>$c->status]))->groupBy('product_id');
  $products=\App\Models\Product::query()->where('business_id',$businessId)->whereIn('id',$rows->keys())->when($request->filled('search'),fn($q)=>$q->where(fn($q)=>$q->where('name','ilike','%'.$request->query('search').'%')->orWhere('code','ilike','%'.$request->query('search').'%')->orWhere('barcode','ilike','%'.$request->query('search').'%')))->get()->map(function($p)use($rows,$branch,$businessId){$r=$rows[$p->id];$sum=fn($s)=>$r->where('status',$s)->sum('quantity');$physical=ProductBranchStock::query()->where('business_id',$businessId)->where('branch_id',$branch->id)->where('product_id',$p->id)->value('stock')??'0';return ['product'=>$p->only(['id','name','code','barcode']),'physical_stock'=>$physical,'pending'=>$sum('pending'),'confirmed'=>$sum('confirmed'),'not_invoiced'=>$sum('not_invoiced'),'stock_control'=>bcadd((string)$physical,(string)$sum('pending'),4)];})->values();
  return Inertia::render('ManualBilling/Inventory',['rows'=>$products,'adjustments'=>ManualBillingAdjustment::query()->where('business_id',$businessId)->where('branch_id',$branch->id)->latest()->limit(100)->get(),'branch'=>$branch->only(['id','name']),'filters'=>['search'=>$request->query('search','')]]);
 }
 public function adjust(Request $request){$b=currentBusinessId();$branch=BranchInventory::activeBranch($b);abort_unless(Permissions::userHas($request->user(),Permissions::MANUAL_BILLING_ADJUST),403);$d=$request->validate(['product_id'=>['required','integer'],'quantity'=>['required','regex:/^-?\d+(?:\.\d{1,4})?$/','not_in:0'],'reason'=>['required','string','min:3'],'idempotency_key'=>['required','string','min:8','max:120']]);$p=\App\Models\Product::query()->where('business_id',$b)->findOrFail($d['product_id']);$a=ManualBillingAdjustment::query()->firstOrCreate(['business_id'=>$b,'idempotency_key'=>$d['idempotency_key']],['branch_id'=>$branch->id,'product_id'=>$p->id,'quantity'=>$d['quantity'],'reason'=>$d['reason'],'created_by'=>$request->user()->id]);return back()->with('success','Ajuste de control registrado.');}
 public function reverseAdjustment(Request $request,ManualBillingAdjustment $adjustment){$b=currentBusinessId();abort_unless((int)$adjustment->business_id===$b,403);abort_unless(Permissions::userHas($request->user(),Permissions::MANUAL_BILLING_ADJUST),403);$d=$request->validate(['reason'=>['required','string','min:3'],'idempotency_key'=>['required','string','min:8','max:120']]);ManualBillingAdjustment::query()->firstOrCreate(['business_id'=>$b,'idempotency_key'=>$d['idempotency_key']],['branch_id'=>$adjustment->branch_id,'product_id'=>$adjustment->product_id,'quantity'=>bcmul((string)$adjustment->quantity,'-1',4),'reason'=>'Reversión: '.$d['reason'],'reversal_of_id'=>$adjustment->id,'created_by'=>$request->user()->id]);return back()->with('success','Ajuste revertido.');}
 public function bulkResolve(Request $request){$d=$request->validate(['ids'=>['required','array','min:1'],'ids.*'=>['integer'],'status'=>['required','in:confirmed,not_invoiced'],'reason'=>['nullable','string']]);$b=currentBusinessId();$branch=BranchInventory::activeBranch($b);$permission=$d['status']==='confirmed'?Permissions::MANUAL_BILLING_CONFIRM:Permissions::MANUAL_BILLING_SKIP;abort_unless(Permissions::userHas($request->user(),$permission),403);$done=0;foreach(ManualBillingControl::query()->where('business_id',$b)->where('branch_id',$branch->id)->whereIn('id',$d['ids'])->lockForUpdate()->get() as $c){if($c->status==='pending'){app(\App\Services\ManualBillingControlService::class)->resolve($c,$d['status'],$d['reason']??null,$request->user()->id);$done++;}}return back()->with('success',"{$done} controles actualizados.");}
}
