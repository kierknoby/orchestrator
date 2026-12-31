<?php
declare(strict_types=1);

require_once __DIR__.'/../Engine/RecordingMediaCaptureWorkflow.php';
require_once __DIR__.'/../Engine/RecordingMediaArchive.php';
require_once __DIR__.'/../Engine/RecordingMediaImportPlanner.php';

use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
use FreePBX\modules\Orchestrator\Engine\PlanManifest;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaArchive;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaCaptureWorkflow;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaImportPlanner;

function importPlanCheck(bool $ok,string $message):void
{
    if (!$ok) { throw new RuntimeException('FAIL: '.$message); }
    echo "PASS: $message\n";
}
function resignCapture(array $capture):string
{
    foreach ($capture['sections'] as $name=>$rows) {
        usort($rows,static function($a,$b){return strcmp(ConfigurationCapture::encode($a),ConfigurationCapture::encode($b));});
        $capture['sections'][$name]=$rows;
        $capture['hashes'][$name]=hash('sha256',ConfigurationCapture::encode($rows));
    }
    return ConfigurationCapture::encode($capture);
}

$temporary=sys_get_temp_dir().'/orchestrator-media-import-'.bin2hex(random_bytes(8));
if (!mkdir($temporary,0700)) { throw new RuntimeException('Cannot create import planner contract workspace.'); }
try {
    $sourceSounds=$temporary.'/source-sounds';
    mkdir($sourceSounds.'/en/custom',0700,true);
    mkdir($sourceSounds.'/en_US/custom',0700,true);
    $payloads=['after-01'=>'matching synthetic greeting','after-02'=>'archived conflicting greeting',
        'welcome-main'=>'symlink synthetic greeting','welcome-alt'=>'new synthetic greeting'];
    file_put_contents($sourceSounds.'/en/custom/after-01.wav',$payloads['after-01']);
    file_put_contents($sourceSounds.'/en/custom/after-02.wav',$payloads['after-02']);
    file_put_contents($sourceSounds.'/en_US/custom/welcome-main.wav',$payloads['welcome-main']);
    file_put_contents($sourceSounds.'/en_US/custom/welcome-alt.wav',$payloads['welcome-alt']);
    $reference=(string)file_get_contents(__DIR__.'/fixtures/recordings.json');
    $envelope=ConfigurationCapture::encode((new RecordingMediaCaptureWorkflow())->build($reference,$sourceSounds,['en','en_US'],['wav']));
    $archivePath=$temporary.'/portable.zip';
    (new RecordingMediaArchive())->export($envelope,$sourceSounds,['After Hours','Welcome'],$archivePath,true);

    $targetSounds=$temporary.'/target-sounds';
    mkdir($targetSounds.'/en/custom',0700,true);
    mkdir($targetSounds.'/en_US/custom',0700,true);
    file_put_contents($targetSounds.'/en/custom/after-01.wav',$payloads['after-01']);
    file_put_contents($targetSounds.'/en/custom/after-02.wav','different local payload');
    if (!symlink($targetSounds.'/en/custom/after-01.wav',$targetSounds.'/en_US/custom/welcome-main.wav')) {
        throw new RuntimeException('Cannot create target symlink fixture.');
    }

    $target=json_decode($reference,true,16,JSON_THROW_ON_ERROR);
    $target['source']='synthetic-import-target';
    $target['captured_at']='2026-01-16T12:00:00Z';
    $target['sections']['recordings']=[['Unrelated Local Recording','custom/not-in-archive','No archive definition','0','en']];
    $targetCapture=resignCapture($target);
    $plan=(new RecordingMediaImportPlanner())->plan($archivePath,$targetSounds,$targetCapture);
    $classifications=[];
    foreach ($plan['files'] as $file) { $classifications[$file['classification']][]=$file['archive_path']; }
    importPlanCheck(($plan['status']??null)==='review_only' && ($plan['execution_enabled']??true)===false
        && PlanManifest::verify($plan),'planner emits a sealed review-only artifact with execution disabled');
    importPlanCheck(($plan['target_identity']??null)==='synthetic-import-target'
        && ($plan['archive']['sha256']??null)===hash_file('sha256',$archivePath)
        && ($plan['target_precondition']['recordings_sha256']??null)===json_decode($targetCapture,true,16,JSON_THROW_ON_ERROR)['hashes']['recordings'],
        'plan binds archive integrity, target identity, and target capture state');
    importPlanCheck(isset($classifications['already_matching'],$classifications['eligible_for_creation'],
        $classifications['conflicting'],$classifications['unverifiable']),
        'archive files are classified as matching, eligible, conflicting, or unverifiable');
    importPlanCheck(count($plan['files'])===4 && count($plan['operations'])===1
        && $plan['operations'][0]['operation']==='create' && $plan['operations'][0]['replace_existing']===false
        && $plan['operations'][0]['destination']==='en_US/custom/welcome-alt.wav',
        'all archive files are checked even without local recording definitions and only missing paths are create candidates');
    importPlanCheck(in_array('audio/en/custom/after-02.wav',$plan['conflicting_files'],true)
        && !in_array('audio/en/custom/after-02.wav',array_column($plan['operations'],'path'),true)
        && file_get_contents($targetSounds.'/en/custom/after-02.wav')==='different local payload',
        'conflicting destination content is never proposed for overwrite or modified');
    importPlanCheck(file_exists($targetSounds.'/en_US/custom/welcome-main.wav') && is_link($targetSounds.'/en_US/custom/welcome-main.wav'),
        'unverifiable symlink destination remains untouched');

    $ancestorSounds=$temporary.'/ancestor-sounds';
    mkdir($ancestorSounds.'/en',0700,true);
    symlink($targetSounds.'/en/custom',$ancestorSounds.'/en/custom');
    try { (new RecordingMediaImportPlanner())->plan($archivePath,$ancestorSounds,$targetCapture); throw new RuntimeException('Symlinked destination ancestor was accepted.'); }
    catch (InvalidArgumentException $expected) { importPlanCheck(true,'unsafe symlinked destination ancestors are rejected'); }

    $unsafeRoot=$temporary.'/unsafe-root';
    symlink($targetSounds,$unsafeRoot);
    try { (new RecordingMediaImportPlanner())->plan($archivePath,$unsafeRoot,$targetCapture); throw new RuntimeException('Symlink sounds root was accepted.'); }
    catch (InvalidArgumentException $expected) { importPlanCheck(true,'unsafe trusted sounds root is rejected'); }
    $invalidArchive=$temporary.'/invalid.zip'; file_put_contents($invalidArchive,'invalid');
    try { (new RecordingMediaImportPlanner())->plan($invalidArchive,$targetSounds,$targetCapture); throw new RuntimeException('Invalid archive was accepted.'); }
    catch (InvalidArgumentException $expected) { importPlanCheck(true,'invalid archive is rejected before planning'); }
} finally {
    $remove=function(string $path)use(&$remove):void {
        if (is_link($path) || is_file($path)) { unlink($path); return; }
        if (!is_dir($path)) { return; }
        foreach (scandir($path)?:[] as $entry) { if ($entry!=='.' && $entry!=='..') { $remove($path.DIRECTORY_SEPARATOR.$entry); } }
        rmdir($path);
    };
    $remove($temporary);
}
