<?php
use App\Models\{Timesheet,User,Project,Service,Approver,Customer,Task};
$owner = User::where('email','lcasado@cerevelo.com')->first(); $jarvis = User::where('email','jrodriguez@cerevelo.com')->first();
$ketsy = Approver::where('email','kfigueroa@amsipr.com')->first();
$co = $owner->company; $cust = Customer::where('company_id',$co->id)->first();
$p2 = Project::create(['company_id'=>$co->id,'code'=>'AMSIWEB','name'=>'AMSI Portal Web','customer_id'=>$cust->id,'billable'=>true,'bill_rate'=>100,'active'=>true]);
$p2->users()->sync([$jarvis->id]);
$svc = $p2->services()->first(); $svc->update(['name'=>'General','capture_mode'=>'total','approval_mode'=>'both','bill_rate'=>100,'billable'=>true,'active'=>true]);
$svc->internalApprovers()->sync([$owner->id]); $svc->externalApprovers()->sync([$ketsy->id]);
$p1 = Project::where('code','AMSIPITS')->first(); $s1 = $p1->services()->where('name','Development')->first(); $t1 = Task::where('project_id',$p1->id)->where('active',true)->first();
$entries = app(App\Services\EntryService::class); $sheets = app(App\Services\SheetService::class);
$day = now('America/Puerto_Rico')->startOfWeek(\Carbon\Carbon::SUNDAY)->addDay()->toDateString();
$entries->save($jarvis, ['project_id'=>$p1->id,'service_id'=>$s1->id,'task_id'=>$t1->id,'work_date'=>$day,'hours'=>4,'note'=>'Desarrollo']);
$entries->save($jarvis, ['project_id'=>$p2->id,'service_id'=>$svc->id,'work_date'=>$day,'hours'=>3,'note'=>'Portal']);
$sheet = Timesheet::where('user_id',$jarvis->id)->where('status','draft')->first();
$sent = $sheets->submitDays($jarvis, $day, null, 'app', false)->first();
$sheets->internalApprove($sent->fresh(), $owner, null);
echo 'sheet '.$sent->id.' '.$sent->fresh()->status.' '.$sent->fresh()->stage.' day '.$day."\n";
