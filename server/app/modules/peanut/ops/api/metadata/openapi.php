<?php
declare(strict_types=1);

$string = ['type'=>'string'];
$target = ['type'=>'object','nullable'=>true,'required'=>['release_key','migrations','notes','sha256'],
    'properties'=>['release_key'=>$string,'migrations'=>['type'=>'integer'],'notes'=>$string,'sha256'=>$string]];
$task = ['type'=>'object','required'=>['task_key','status','current_step'],
    'properties'=>['task_key'=>$string,'status'=>$string,'current_step'=>$string,'created_at'=>$string,
        'target'=>['type'=>'object','properties'=>['release_key'=>$string]],'last_error_code'=>$string+['nullable'=>true]]];
$readiness = ['type'=>'object','required'=>['code','target','source'],'properties'=>['code'=>$string,'target'=>$target,
    'source'=>['type'=>'object','required'=>['runtime'],'properties'=>['runtime'=>['type'=>'object','required'=>['release_key'],
        'properties'=>['release_key'=>$string+['nullable'=>true]]]]]]];
$response = static fn(array $data) => ['200'=>['description'=>'应用升级','content'=>['application/json'=>['schema'=>[
    'type'=>'object','required'=>['data'],'properties'=>['code'=>['type'=>'integer'],'msg'=>$string,'data'=>$data]]]]],
    '403'=>['$ref'=>'#/components/responses/ErrorResponse']];
return ['paths'=>['/adminapi/v1/ops/upgrade'=>[
    'get'=>['tags'=>['Ops'],'operationId'=>'getStandaloneUpgrade','responses'=>$response(['type'=>'object',
        'required'=>['readiness','tasks'],'properties'=>['readiness'=>$readiness,'tasks'=>['type'=>'array','items'=>$task]]])],
    'post'=>['tags'=>['Ops'],'operationId'=>'submitStandaloneUpgrade','parameters'=>[
        ['name'=>'Idempotency-Key','in'=>'header','required'=>true,'schema'=>$string]],'responses'=>$response($task)],
]]];
