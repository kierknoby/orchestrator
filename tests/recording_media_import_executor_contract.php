<?php
declare(strict_types=1);

require_once __DIR__.'/../Engine/RecordingMediaCaptureWorkflow.php';
require_once __DIR__.'/../Engine/RecordingMediaArchive.php';
require_once __DIR__.'/../Engine/RecordingMediaImportPlanner.php';
require_once __DIR__.'/../Engine/RecordingMediaImportExecutor.php';

use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
use FreePBX\modules\Orchestrator\Engine\PlanManifest;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaArchive;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaCaptureWorkflow;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaImportExecutor;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaImportPlanner;

function executorCheck(bool $ok,string $message):void
{
    if (!$ok) { throw new RuntimeException('FAIL: '.$message); }
    echo "PASS: $message\n";
}
function resignTarget(array $capture):string
{
    foreach ($capture['sections'] as $name=>$rows) {
        usort($rows,static function($a,$b){return strcmp(ConfigurationCapture::encode($a),ConfigurationCapture::encode($b));});
        $capture['sections'][$name]=$rows;
        $capture['hashes'][$name]=hash('sha256',ConfigurationCapture::encode($rows));
    }
    return ConfigurationCapture::encode($capture);
}
function buildExecutorFixture(string $base):array
{
    $source=$base.'/source'; mkdir($source.'/en/custom',0700,true); mkdir($source.'/en_US/custom',0700,true);
    $payloads=['after-01'=>'matching synthetic greeting','after-02'=>'archived conflicting greeting',
        'welcome-main'=>'symlink synthetic greeting','welcome-alt'=>'new synthetic greeting'];
    foreach (['en/custom/after-01','en/custom/after-02','en_US/custom/welcome-main','en_US/custom/welcome-alt'] as $name) {
        file_put_contents($source.'/'.$name.'.wav',$payloads[basename($name)]);
    }
    $reference=(string)file_get_contents(__DIR__.'/fixtures/recordings.json');
    $envelope=ConfigurationCapture::encode((new RecordingMediaCaptureWorkflow())->build($reference,$source,['en','en_US'],['wav']));
    $archive=$base.'/media.zip'; (new RecordingMediaArchive())->export($envelope,$source,['After Hours','Welcome'],$archive,true);
    $target=$base.'/target'; mkdir($target.'/en/custom',0700,true); mkdir($target.'/en_US/custom',0700,true);
    file_put_contents($target.'/en/custom/after-01.wav',$payloads['after-01']);
    file_put_contents($target.'/en/custom/after-02.wav','different local payload');
    if (!symlink($target.'/en/custom/after-01.wav',$target.'/en_US/custom/welcome-main.wav')) { throw new RuntimeException('Cannot create target symlink.'); }
    $raw=json_decode($reference,true,16,JSON_THROW_ON_ERROR); $raw['source']='synthetic-executor-target';
    $raw['captured_at']='2026-01-16T12:00:00Z';
    $raw['sections']['recordings']=[['Unrelated Local Recording','custom/not-in-archive','No archive definition','0','en']];
    $targetCapture=resignTarget($raw);
    $plan=(new RecordingMediaImportPlanner())->plan($archive,$target,$targetCapture);
    return [$archive,$target,$targetCapture,$plan,$payloads];
}
function removeTree(string $path):void
{
    if (is_link($path) || is_file($path)) { unlink($path); return; }
    if (!is_dir($path)) { return; }
    foreach (scandir($path)?:[] as $entry) { if ($entry!=='.' && $entry!=='..') { removeTree($path.DIRECTORY_SEPARATOR.$entry); } }
    rmdir($path);
}

$temporary=sys_get_temp_dir().'/orchestrator-media-executor-'.bin2hex(random_bytes(8));
if (!mkdir($temporary,0700)) { throw new RuntimeException('Cannot create executor contract workspace.'); }
try {
    $base=$temporary.'/success'; mkdir($base,0700);
    [$archive,$target,$targetCapture,$plan,$payloads]=buildExecutorFixture($base);
    $executor=new RecordingMediaImportExecutor();
    try { $executor->execute($archive,$target,$targetCapture,$plan,str_repeat('0',64)); throw new RuntimeException('Wrong approval hash succeeded.'); }
    catch (InvalidArgumentException $expected) { executorCheck(!file_exists($target.'/en_US/custom/welcome-alt.wav'),'explicit plan-hash approval is required'); }
    $forgedPlan=$plan; $forgedPlan['files'][0]['classification']='eligible_for_creation';
    $forgedPlan=PlanManifest::seal($forgedPlan);
    try { $executor->execute($archive,$target,$targetCapture,$forgedPlan,$forgedPlan['plan_sha256']); throw new RuntimeException('Reclassified sealed plan succeeded.'); }
    catch (InvalidArgumentException $expected) { executorCheck(!file_exists($target.'/en_US/custom/welcome-alt.wav'),'execution rejects a re-sealed plan that does not encode the planned target state'); }
    try { $executor->execute($archive,$target,$targetCapture,$plan,$plan['plan_sha256']); throw new RuntimeException('Plan with conflicts was executed.'); }
    catch (InvalidArgumentException $expected) { executorCheck(!file_exists($target.'/en_US/custom/welcome-alt.wav'),'conflicts or unverifiable destinations block the whole import'); }

    $cleanBase=$temporary.'/clean'; mkdir($cleanBase,0700);
    [$archive,$target,$targetCapture,$plan,$payloads]=buildExecutorFixture($cleanBase);
    unlink($target.'/en/custom/after-02.wav'); unlink($target.'/en_US/custom/welcome-main.wav');
    $plan=(new RecordingMediaImportPlanner())->plan($archive,$target,$targetCapture);
    executorCheck($plan['conflicting_files']===[] && $plan['unverifiable_files']===[],'clean fixture contains only matching and missing destinations');
    $result=(new RecordingMediaImportExecutor())->execute($archive,$target,$targetCapture,$plan,$plan['plan_sha256']);
    $createdPath=$target.'/en_US/custom/welcome-alt.wav';
    executorCheck($result['status']==='completed' && count($result['created'])===3
        && file_get_contents($createdPath)===$payloads['welcome-alt']
        && (fileperms($createdPath)&0777)===0600 && $result['database_modified']===false
        && $result['freepbx_reloaded']===false,'approved create-only files are created privately and verified afterwards without database changes or reload');
    $retry=(new RecordingMediaImportExecutor())->execute($archive,$target,$targetCapture,$plan,$plan['plan_sha256']);
    executorCheck($retry['status']==='completed' && $retry['created']===[] && count($retry['already_matching'])===4,
        'repeated execution is idempotent and reports already matching files');

    $missingDirsBase=$temporary.'/missing-custom-dirs'; mkdir($missingDirsBase,0700);
    [$archive,$target,$targetCapture,$plan,$payloads]=buildExecutorFixture($missingDirsBase);
    foreach (['after-01','after-02'] as $name) { unlink($target.'/en/custom/'.$name.'.wav'); }
    foreach (['welcome-main','welcome-alt'] as $name) {
        $path=$target.'/en_US/custom/'.$name.'.wav';
        if (is_file($path) || is_link($path)) { unlink($path); }
    }
    rmdir($target.'/en/custom'); rmdir($target.'/en_US/custom');
    chmod($target.'/en',0750); chmod($target.'/en_US',0755);
    $languageModes=[fileperms($target.'/en')&0777,fileperms($target.'/en_US')&0777];
    $languageOwners=[lstat($target.'/en'),lstat($target.'/en_US')];
    $plan=(new RecordingMediaImportPlanner())->plan($archive,$target,$targetCapture);
    $directoryResult=(new RecordingMediaImportExecutor())->execute($archive,$target,$targetCapture,$plan,$plan['plan_sha256']);
    executorCheck($directoryResult['status']==='completed'
        && file_get_contents($target.'/en/custom/after-02.wav')===$payloads['after-02']
        && file_get_contents($target.'/en_US/custom/welcome-main.wav')===$payloads['welcome-main']
        && (fileperms($target.'/en/custom')&0777)===$languageModes[0]
        && (fileperms($target.'/en_US/custom')&0777)===$languageModes[1]
        && lstat($target.'/en/custom')['uid']===$languageOwners[0]['uid']
        && lstat($target.'/en/custom')['gid']===$languageOwners[0]['gid']
        && lstat($target.'/en_US/custom')['uid']===$languageOwners[1]['uid']
        && lstat($target.'/en_US/custom')['gid']===$languageOwners[1]['gid']
        && (fileperms($target.'/en/custom/after-02.wav')&0777)===0600
        && lstat($target.'/en/custom/after-02.wav')['uid']===$languageOwners[0]['uid']
        && lstat($target.'/en/custom/after-02.wav')['gid']===$languageOwners[0]['gid'],
        'missing custom directories and audio inherit trusted parent ownership and appropriate permissions');

    $wrongApprovalBase=$temporary.'/wrong-approval'; mkdir($wrongApprovalBase,0700);
    [$archive,$target,$targetCapture,$plan]=buildExecutorFixture($wrongApprovalBase);
    $tamperedPlan=$plan;
    foreach ($tamperedPlan['operations'] as &$operation) { $operation['destination']='en/custom/after-01.wav'; }
    unset($operation);
    $tamperedPlan=PlanManifest::seal($tamperedPlan);
    try { $executor->execute($archive,$target,$targetCapture,$tamperedPlan,$tamperedPlan['plan_sha256']); throw new RuntimeException('Tampered destination was accepted.'); }
    catch (InvalidArgumentException $expected) { executorCheck(!file_exists($target.'/en_US/custom/welcome-alt.wav'),'approved operation destination must match its archive path'); }

    $changedBase=$temporary.'/changed-target'; mkdir($changedBase,0700);
    [$archive,$target,$targetCapture,$plan]=buildExecutorFixture($changedBase);
    $changed=json_decode($targetCapture,true,16,JSON_THROW_ON_ERROR); $changed['source']='other-target';
    $changedCapture=resignTarget($changed);
    try { $executor->execute($archive,$target,$changedCapture,$plan,$plan['plan_sha256']); throw new RuntimeException('Changed target identity succeeded.'); }
    catch (InvalidArgumentException $expected) { executorCheck(!file_exists($target.'/en_US/custom/welcome-alt.wav'),'changed target identity/configuration is rejected before writes'); }

    $changedConfigBase=$temporary.'/changed-config'; mkdir($changedConfigBase,0700);
    [$archive,$target,$targetCapture,$plan]=buildExecutorFixture($changedConfigBase);
    $changedConfig=json_decode($targetCapture,true,16,JSON_THROW_ON_ERROR);
    $changedConfig['sections']['pending_reload'][0][0]='true';
    $changedConfigCapture=resignTarget($changedConfig);
    try { $executor->execute($archive,$target,$changedConfigCapture,$plan,$plan['plan_sha256']); throw new RuntimeException('Changed configuration state succeeded.'); }
    catch (InvalidArgumentException $expected) { executorCheck(!file_exists($target.'/en_US/custom/welcome-alt.wav'),'changed framework/reload configuration state is rejected before writes'); }

    $staleBase=$temporary.'/changed-file'; mkdir($staleBase,0700);
    [$archive,$target,$targetCapture,$plan]=buildExecutorFixture($staleBase);
    file_put_contents($target.'/en_US/custom/welcome-alt.wav','raced conflicting file');
    try { $executor->execute($archive,$target,$targetCapture,$plan,$plan['plan_sha256']); throw new RuntimeException('Changed destination state succeeded.'); }
    catch (InvalidArgumentException $expected) { executorCheck(file_get_contents($target.'/en_US/custom/welcome-alt.wav')==='raced conflicting file',
        'changed destination file state is rejected without overwrite'); }

    $interruptBase=$temporary.'/interrupted'; mkdir($interruptBase,0700);
    [$archive,$target,$targetCapture,$plan,$payloads]=buildExecutorFixture($interruptBase);
    unlink($target.'/en/custom/after-02.wav'); unlink($target.'/en_US/custom/welcome-main.wav');
    $plan=(new RecordingMediaImportPlanner())->plan($archive,$target,$targetCapture);
    $interrupted=false;
    $interrupting=new RecordingMediaImportExecutor(static function(int $written,int $length)use(&$interrupted):void {
        if ($written>0 && !$interrupted) { $interrupted=true; throw new RuntimeException('synthetic interrupted write'); }
    });
    $partial=$interrupting->execute($archive,$target,$targetCapture,$plan,$plan['plan_sha256']);
    executorCheck($partial['status']==='partial_failure' && count($partial['failures'])===1
        && !file_exists($target.'/en/custom/after-02.wav')
        && file_get_contents($target.'/en_US/custom/welcome-alt.wav')===$payloads['welcome-alt'],
        'interrupted write is cleaned up and partial completion is reported accurately');
    $retryResult=(new RecordingMediaImportExecutor())->execute($archive,$target,$targetCapture,$plan,$plan['plan_sha256']);
    executorCheck($retryResult['status']==='completed' && count($retryResult['created'])===1
        && count($retryResult['already_matching'])===3,'retry completes only the remaining missing file');
} finally { removeTree($temporary); }
