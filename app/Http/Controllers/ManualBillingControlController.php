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
  return Inertia::render('ManualBilling/Inventory',['rows'=>$products,'branch'=>$branch->only(['id','name']),'filters'=>['search'=>$request->query('search','')]]);
 }
}
