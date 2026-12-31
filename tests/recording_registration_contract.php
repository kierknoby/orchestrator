<?php
declare(strict_types=1);

require_once __DIR__.'/../Engine/RecordingMediaCaptureWorkflow.php';
require_once __DIR__.'/../Engine/RecordingMediaArchive.php';
require_once __DIR__.'/../Engine/RecordingRegistrationPlanner.php';
require_once __DIR__.'/../Engine/RecordingRegistrationExecutor.php';

use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaArchive;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaCaptureWorkflow;
use FreePBX\modules\Orchestrator\Engine\RecordingRegistrationPlanner;
use FreePBX\modules\Orchestrator\Engine\RecordingRegistrationExecutor;

function registrationCheck(bool $ok,string $message):void
{
    if (!$ok) { throw new RuntimeException('FAIL: '.$message); }
    echo "PASS: $message\n";
}
function registrationCapture(array $capture,array $rows,string $time):string
{
    $capture['sections']['recordings']=$rows; $capture['captured_at']=$time;
    foreach ($capture['sections'] as $name=>$values) {
        usort($values,static function($a,$b){return strcmp(ConfigurationCapture::encode($a),ConfigurationCapture::encode($b));});
        $capture['sections'][$name]=$values;
        $capture['hashes'][$name]=hash('sha256',ConfigurationCapture::encode($values));
    }
    return ConfigurationCapture::encode($capture);
}
final class MockNativeRecordings
{
    public $calls=[];
    public function addRecording($name,$description,$files,$fcode=0,$fcode_pass='',$fcode_lang='')
    {
        $this->calls[]=[$name,$description,$files,$fcode,$fcode_pass,$fcode_lang];
        return 800+count($this->calls);
    }
}
$temporary=sys_get_temp_dir().'/orchestrator-registration-'.bin2hex(random_bytes(8));
if (!mkdir($temporary,0700)) { throw new RuntimeException('Cannot create registration contract directory.'); }
try {
    $sounds=$temporary.'/sounds'; mkdir($sounds.'/en/custom',0700,true); mkdir($sounds.'/en_US/custom',0700,true);
    foreach (['after-01'=>'synthetic after 01','after-02'=>'synthetic after 02'] as $name=>$bytes) {
        file_put_contents($sounds.'/en/custom/'.$name.'.wav',$bytes);
    }
    foreach (['welcome-main'=>'synthetic welcome main','welcome-alt'=>'synthetic welcome alt'] as $name=>$bytes) {
        file_put_contents($sounds.'/en_US/custom/'.$name.'.wav',$bytes);
    }
    $source=file_get_contents(__DIR__.'/fixtures/recordings.json');
    $envelope=ConfigurationCapture::encode((new RecordingMediaCaptureWorkflow())->build($source,$sounds,['en','en_US'],['wav']));
    $archive=$temporary.'/recordings.zip';
    (new RecordingMediaArchive())->export($envelope,$sounds,['After Hours','Welcome'],$archive,true);
    $base=json_decode($source,true,20,JSON_THROW_ON_ERROR);
    $emptyTarget=registrationCapture($base,[],gmdate('Y-m-d\\TH:i:s\\Z',time()-5));
    $planner=new RecordingRegistrationPlanner();
    $plan=$planner->plan($archive,$sounds,$emptyTarget);
    registrationCheck($plan['kind']==='create_only_system_recordings_registration'
        && \FreePBX\modules\Orchestrator\Engine\PlanManifest::verify($plan)
        && $plan['files'][0]['classification']==='eligible_for_creation'
        && $plan['files'][1]['classification']==='blocked_feature_code'
        && $plan['operations'][0]['fcode']===0 && $plan['operations'][0]['fcode_pass']==='',
        'plan seals create-only logical identities and blocks enabled feature-code recordings');

    $matchingTarget=registrationCapture($base,[$base['sections']['recordings'][0]],gmdate('Y-m-d\\TH:i:s\\Z',time()-5));
    $matching=$planner->plan($archive,$sounds,$matchingTarget);
    registrationCheck($matching['files'][0]['classification']==='already_matching',
        'matching local recording definition is detected by displayname and full metadata');
    $conflictRow=$base['sections']['recordings'][0]; $conflictRow[2]='different description';
    $conflict=$planner->plan($archive,$sounds,registrationCapture($base,[$conflictRow],gmdate('Y-m-d\\TH:i:s\\Z',time()-5)));
    registrationCheck($conflict['files'][0]['classification']==='conflicting_definition'
        && $conflict['operations']===[], 'same displayname with conflicting definition is blocked, never replaced');
    $duplicates=$planner->plan($archive,$sounds,registrationCapture($base,[$conflictRow,$conflictRow],gmdate('Y-m-d\\TH:i:s\\Z',time()-5)));
    registrationCheck($duplicates['files'][0]['classification']==='duplicate_identity'
        && $duplicates['operations']===[], 'duplicate target logical identities block registration');

    $fresh=registrationCapture($base,[],gmdate('Y-m-d\\TH:i:s\\Z'));
    $api=new MockNativeRecordings();
    try { (new RecordingRegistrationExecutor())->execute($archive,$sounds,$fresh,$plan,str_repeat('0',64),$api); throw new RuntimeException('Incorrect approval succeeded.'); }
    catch (InvalidArgumentException $expected) { registrationCheck($api->calls===[],'incorrect plan approval prevents all native calls'); }
    $result=(new RecordingRegistrationExecutor())->execute($archive,$sounds,$fresh,$plan,$plan['plan_sha256'],$api);
    registrationCheck($result['status']==='partial_failure' && $result['recording_ids']===['After Hours'=>801]
        && $result['blocked'][0]['displayname']==='Welcome'
        && $api->calls===[['After Hours','After-hours greeting','custom/after-01&custom/after-02',0,'','en']],
        'approved execution calls native API with exact signature and returns allocated logical-name mapping');
    registrationCheck($result['apply_config_pending']===true && $result['reload_triggered']===false
        && $result['database_modified_via_direct_sql']===false,
        'native API may mark Apply Config pending but executor never reloads or writes SQL directly');

    $changed=$sounds.'/en/custom/after-02.wav'; file_put_contents($changed,'changed checksum');
    $api2=new MockNativeRecordings();
    try { (new RecordingRegistrationExecutor())->execute($archive,$sounds,$fresh,$plan,$plan['plan_sha256'],$api2); throw new RuntimeException('Changed audio was registered.'); }
    catch (InvalidArgumentException $expected) { registrationCheck($api2->calls===[],'changed required audio checksum is rejected before registration'); }
} finally {
    $remove=function(string $path)use(&$remove):void {
        if (is_link($path) || is_file($path)) { unlink($path); return; }
        if (!is_dir($path)) { return; }
        foreach (scandir($path)?:[] as $entry) { if ($entry!=='.' && $entry!=='..') { $remove($path.DIRECTORY_SEPARATOR.$entry); } }
        rmdir($path);
    };
    $remove($temporary);
}
