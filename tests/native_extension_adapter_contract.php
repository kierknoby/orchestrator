<?php
declare(strict_types=1);

require __DIR__.'/../Engine/NativeExtensionAdapter.php';

use FreePBX\modules\Orchestrator\Engine\NativeExtensionAdapter;

final class MockExtensionCore
{
    public $calls=[];
    public $validationResult=true;
    public $importResult=true;
    public $throwValidation=false;
    public $throwImport=false;
    public function bulkhandlerValidate($type,array $data)
    {
        $this->calls[]=['validate',$type,$data];
        if ($this->throwValidation) { throw new RuntimeException('private validation detail'); }
        return $this->validationResult;
    }
    public function bulkhandlerImport($type,array $data,$replace)
    {
        $this->calls[]=['import',$type,$data,$replace];
        if ($this->throwImport) { throw new RuntimeException('private import detail'); }
        return $this->importResult;
    }
}

$checks=0;
function adapterCheck(bool $condition,string $message):void
{
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: '.$message); }
    ++$checks;
    echo "PASS: $message\n";
}
function prerequisites():array
{
    return ['target_identity'=>true,'target_freshness'=>true,'target_driver'=>true,
        'feature_conflict_check'=>true,'voicemail_emergency_review'=>true,'backup_rollback'=>true];
}
function fixture():array
{
    return ['extension'=>['999','New Local User','', 'novm'],
        'device'=>['999','pjsip','999','fixed','',''],
        'target'=>['sections'=>['extensions'=>[['100','Existing User','','novm']],
            'devices'=>[['100','pjsip','100','fixed','','']]]]];
}
function invokeAdapter(MockExtensionCore $core,array $identity,?array $prerequisiteSet=null,?callable $postVerifier=null):array
{
    $input=fixture();
    $checks=0;
    $reader=static function(string $number)use(&$checks,$identity,$core):array {
        ++$checks;
        return $identity;
    };
    $result=NativeExtensionAdapter::execute($core,$input['extension'],$input['device'],$input['target'],$reader,$prerequisiteSet??prerequisites(),$postVerifier??static function(){return true;});
    return [$result,$checks];
}
function verifiedPostState(string $extension):bool { return $extension==='999'; }

$core=new MockExtensionCore();
[$success,$identityChecks]=invokeAdapter($core,['user_exists'=>false,'device_exists'=>false,'device_user_exists'=>false]);
adapterCheck($success['status']==='created_verified' && $success['verification_required']===true
    && $success['verification_status']==='passed','successful create returns sanitised post-verification status');
adapterCheck($identityChecks===1 && array_column($core->calls,0)===['validate','import'],
    'live identity conflict check occurs after validation and immediately before import');
adapterCheck($core->calls[0][1]==='extensions' && $core->calls[1][1]==='extensions' && $core->calls[1][3]===false,
    'Core validate/import APIs use extensions type and import explicitly disables replacement');
$secret=$core->calls[0][2]['secret']??'';
adapterCheck(is_string($secret) && preg_match('/^[a-f0-9]{64}$/D',$secret)===1
    && hash_equals($secret,$core->calls[1][2]['secret']??'')
    && !isset($core->calls[0][2]['password'],$core->calls[0][2]['devinfo_secret']),
    'secure credential is generated locally and supplied only to validation/import');
adapterCheck(strpos(json_encode($success,JSON_THROW_ON_ERROR),'secret')===false
    && strpos(json_encode($success,JSON_THROW_ON_ERROR),$secret)===false,'credential is absent from returned result');
adapterCheck(($success['extension']??null)==='999' && ($success['operation']??null)==='create','sanitised success identifies created extension without returning credential');

$core=new MockExtensionCore(); $verificationCalls=0;
[$unverified]=invokeAdapter($core,['user_exists'=>false,'device_exists'=>false,'device_user_exists'=>false],null,static function()use(&$verificationCalls){++$verificationCalls; return false;});
adapterCheck($unverified['status']==='created_pending_verification' && $unverified['verification_status']==='not_confirmed'
    && $unverified['verification_required']===true && $verificationCalls===1,'failed post-operation check is surfaced as unconfirmed, never success');

$core=new MockExtensionCore();
[$verificationError]=invokeAdapter($core,['user_exists'=>false,'device_exists'=>false,'device_user_exists'=>false],null,static function(){throw new RuntimeException('private verification error');});
adapterCheck($verificationError['status']==='created_pending_verification' && $verificationError['verification_status']==='failed_to_verify'
    && strpos(json_encode($verificationError,JSON_THROW_ON_ERROR),'private verification error')===false,'post-operation verification exception is sanitised');

$core=new MockExtensionCore();
[$conflict,$identityChecks]=invokeAdapter($core,['user_exists'=>false,'device_exists'=>true,'device_user_exists'=>false]);
adapterCheck($conflict['status']==='rejected_identity_conflict' && $identityChecks===1
    && count($core->calls)===1 && $core->calls[0][0]==='validate','live device conflict prevents import');

$core=new MockExtensionCore(); $core->validationResult=false;
[$invalid,$identityChecks]=invokeAdapter($core,['user_exists'=>false,'device_exists'=>false,'device_user_exists'=>false]);
adapterCheck($invalid['status']==='validation_failed' && $identityChecks===0 && count($core->calls)===1,
    'Core validation failure stops before identity check and import');

$core=new MockExtensionCore(); $core->throwValidation=true;
[$validationException]=invokeAdapter($core,['user_exists'=>false,'device_exists'=>false,'device_user_exists'=>false]);
adapterCheck($validationException['status']==='validation_failed'
    && strpos(json_encode($validationException,JSON_THROW_ON_ERROR),'private validation detail')===false,
    'Core validation exception is sanitised');

$core=new MockExtensionCore(); $core->validationResult=['errors'=>['private invalid record']];
[$nonBooleanValidation]=invokeAdapter($core,['user_exists'=>false,'device_exists'=>false,'device_user_exists'=>false]);
adapterCheck($nonBooleanValidation['status']==='validation_failed' && count($core->calls)===1,
    'non-boolean Core validation result fails closed');

$core=new MockExtensionCore(); $core->importResult=false;
[$importFailure,$identityChecks]=invokeAdapter($core,['user_exists'=>false,'device_exists'=>false,'device_user_exists'=>false]);
adapterCheck($importFailure['status']==='import_failed' && $identityChecks===1
    && strpos($importFailure['reason'],'verify target state')!==false,'non-confirmed import result requires post-operation state verification');

$core=new MockExtensionCore(); $core->throwImport=true;
[$importException]=invokeAdapter($core,['user_exists'=>false,'device_exists'=>false,'device_user_exists'=>false]);
adapterCheck($importException['status']==='import_failed'
    && strpos(json_encode($importException,JSON_THROW_ON_ERROR),'private import detail')===false,
    'Core import exception is sanitised and does not expose internals');

$core=new MockExtensionCore(); $missing=prerequisites(); $missing['backup_rollback']=false;
[$blocked,$identityChecks]=invokeAdapter($core,['user_exists'=>false,'device_exists'=>false,'device_user_exists'=>false],$missing);
adapterCheck($blocked['status']==='rejected_unverified_prerequisite' && $identityChecks===0 && $core->calls===[],
    'unverified prerequisite blocks all Core and identity operations');

$core=new MockExtensionCore();
$input=fixture(); $input['device'][1]='chan_sip';
$reader=static function(){ throw new RuntimeException('identity reader must not run'); };
$unsupported=NativeExtensionAdapter::execute($core,$input['extension'],$input['device'],$input['target'],$reader,prerequisites(),'verifiedPostState');
adapterCheck($unsupported['status']==='rejected_unsupported_or_conflict' && $core->calls===[],
    'unsupported device technology is rejected without Core calls');

$core=new MockExtensionCore();
$input=fixture(); $input['target']['sections']['devices'][]=['999','pjsip','999','fixed','',''];
$result=NativeExtensionAdapter::execute($core,$input['extension'],$input['device'],$input['target'],static function(){return ['user_exists'=>false,'device_exists'=>false,'device_user_exists'=>false];},prerequisites(),'verifiedPostState');
adapterCheck($result['status']==='rejected_unsupported_or_conflict' && $core->calls===[],
    'existing target device conflict is rejected before Core calls');

$core=new MockExtensionCore();
$input=fixture();
$result=NativeExtensionAdapter::execute($core,$input['extension'],$input['device'],$input['target'],static function(){return ['user_exists'=>false,'device_exists'=>false,'device_user_exists'=>false];},prerequisites(),'verifiedPostState','replace',true);
adapterCheck($result['status']==='rejected_unsupported_or_conflict' && $core->calls===[],
    'replacement request is explicitly rejected before Core calls');

$core=new MockExtensionCore();
$input=fixture();
$identityReads=0;
$reader=static function()use(&$identityReads){++$identityReads; return ['user_exists'=>false,'device_exists'=>false];};
$result=NativeExtensionAdapter::execute($core,$input['extension'],$input['device'],$input['target'],$reader,prerequisites(),'verifiedPostState');
adapterCheck($result['status']==='rejected_identity_conflict' && count($core->calls)===1 && $identityReads===1,
    'incomplete live identity evidence fails closed before import');

$core=new MockExtensionCore();
$input=fixture(); $input['target']['sections']['devices'][]=[];
$result=NativeExtensionAdapter::execute($core,$input['extension'],$input['device'],$input['target'],static function(){return ['user_exists'=>false,'device_exists'=>false,'device_user_exists'=>false];},prerequisites(),'verifiedPostState');
adapterCheck($result['status']==='rejected_unsupported_or_conflict' && $core->calls===[],
    'malformed target identity rows are rejected without warnings or Core calls');

echo "$checks native extension adapter contract checks passed; all Core APIs are mocked and no PBX was contacted.\n";
