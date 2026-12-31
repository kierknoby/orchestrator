<?php
declare(strict_types=1);

require __DIR__.'/../Engine/OrchestrationEngine.php';
require_once __DIR__.'/../Engine/RecordingMediaCaptureWorkflow.php';
require_once __DIR__.'/../Engine/RecordingMediaManifest.php';
require_once __DIR__.'/../Engine/RecordingMediaArchiveInspector.php';
require_once __DIR__.'/../Engine/RecordingMediaImportPlanner.php';
require_once __DIR__.'/../Engine/WorkbenchMediaArchiveStore.php';

use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
use FreePBX\modules\Orchestrator\Engine\OrchestrationEngine;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaCaptureWorkflow;

final class WorkbenchTestConfig
{
    private $directory;
    public function __construct(string $directory) { $this->directory=$directory; }
    public function get(string $key) { return $key==='ASTVARLIBDIR'?$this->directory:null; }
}
final class WorkbenchTestRecordings
{
    public $calls=[];
    public function addRecording($name,$description,$files,$fcode=0,$fcode_pass='',$fcode_lang='')
    {
        $this->calls[]=[$name,$description,$files,$fcode,$fcode_pass,$fcode_lang];
        return 901;
    }
}
final class WorkbenchTestBmoContainer
{
    private $config;
    private $recordings;
    public function __construct(string $directory) { $this->config=new WorkbenchTestConfig($directory); $this->recordings=new WorkbenchTestRecordings(); }
    public function __get(string $name)
    {
        if ($name==='Config') { return $this->config; }
        if ($name==='Recordings') { return $this->recordings; }
        throw new RuntimeException('Unknown dynamic test BMO service.');
    }
}
final class FreePBX
{
    private static $instance;
    public static function Create() { return self::$instance; }
    public static function setInstance($instance):void { self::$instance=$instance; }
}

final class WorkbenchCaptureTestEngine
{
    private $engine;
    private $captureJson;
    private $idCaptureJson;
    private $fail;
    public function __construct(string $captureJson,bool $fail=false,string $idCaptureJson='') { $this->engine=new OrchestrationEngine(); $this->captureJson=$captureJson; $this->idCaptureJson=$idCaptureJson; $this->fail=$fail; }
    public function capture(string $profile='all'):string
    {
        if ($this->fail) { throw new RuntimeException('Synthetic local capture failure.'); }
        if ($profile==='recording_ids' && $this->idCaptureJson!=='') { return $this->idCaptureJson; }
        return $this->captureJson;
    }
    public function __call(string $name,array $arguments) { return $this->engine->$name(...$arguments); }
}

function contractCheck(bool $condition,string $message):void
{
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: '.$message); }
    ++$checks;
    echo "PASS: $message\n";
}
function signCapture(array $capture):array
{
    foreach ($capture['sections'] as $name=>$rows) {
        usort($rows,static function($left,$right){return strcmp(ConfigurationCapture::encode($left),ConfigurationCapture::encode($right));});
        $capture['sections'][$name]=$rows;
        $capture['hashes'][$name]=hash('sha256',ConfigurationCapture::encode($rows));
    }
    return $capture;
}
function requestWorkbench(string $requestPath):string
{
    $descriptors=[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']];
    $process=proc_open([PHP_BINARY,__FILE__,'--worker',$requestPath],$descriptors,$pipes);
    if (!is_resource($process)) { throw new RuntimeException('Unable to start isolated workbench request.'); }
    fclose($pipes[0]);
    $output=stream_get_contents($pipes[1]); fclose($pipes[1]);
    $error=stream_get_contents($pipes[2]); fclose($pipes[2]);
    $status=proc_close($process);
    if ($status!==0) { throw new RuntimeException('Workbench request failed: '.trim((string)$error)); }
    return (string)$output;
}
function runWorkbenchWorker(string $requestPath):void
{
    $request=json_decode((string)file_get_contents($requestPath),true,16,JSON_THROW_ON_ERROR);
    ini_set('session.save_path',$request['session_path']);
    ini_set('session.use_cookies','0');
    session_id($request['session_id']);
    session_start();
    $_SESSION['orchestrator_csrf']=$request['csrf'];
    session_write_close();
    session_start();

    define('FREEPBX_IS_AUTH',true);
    $engine=isset($request['capture_json'])
        ?new WorkbenchCaptureTestEngine($request['capture_json'],($request['capture_failure']??false)===true,$request['id_capture_json']??'')
        :new OrchestrationEngine();
    if (isset($request['astvarlibdir'])) {
        unset($GLOBALS['freepbx']);
        FreePBX::setInstance(new WorkbenchTestBmoContainer($request['astvarlibdir']));
        if (isset($GLOBALS['freepbx']) || isset(FreePBX::Create()->Config) || isset(FreePBX::Create()->Recordings)) {
            throw new RuntimeException('Test BMO setup unexpectedly exposed globals or isset-visible dynamic services.');
        }
    }
    $_SERVER['REQUEST_METHOD']=$request['method'];
    $_POST=$request['post'];
    $_FILES=$request['files']??[];
    ob_start();
    include dirname(__DIR__).'/views/workbench.php';
    echo ob_get_clean();
}

if (($argv[1]??'')==='--worker') {
    runWorkbenchWorker($argv[2]??'');
    exit(0);
}

$checks=0;
$temporaryDirectory=sys_get_temp_dir().'/orchestrator-workbench-contract-'.bin2hex(random_bytes(8));
if (!mkdir($temporaryDirectory,0700)) { throw new RuntimeException('Unable to create isolated session directory.'); }
try {
    $reference=(string)file_get_contents(__DIR__.'/fixtures/reference.json');
    $target=(string)file_get_contents(__DIR__.'/fixtures/target.json');
    $extensionReference=(string)file_get_contents(__DIR__.'/fixtures/extensions-only.json');
    $recordings=(string)file_get_contents(__DIR__.'/fixtures/recordings.json');
    $csrf=str_repeat('c',64);
    $sessionId='wbcontract'.bin2hex(random_bytes(8));
    $makeRequest=static function(string $method,array $post,array $extras=[])use($temporaryDirectory,$csrf,$sessionId):string {
        $path=$temporaryDirectory.'/request-'.bin2hex(random_bytes(5)).'.json';
        $request=array_merge(['method'=>$method,'post'=>$post,'session_path'=>$temporaryDirectory,'session_id'=>$sessionId,'csrf'=>$csrf],$extras);
        if (file_put_contents($path,json_encode($request,JSON_THROW_ON_ERROR))===false) { throw new RuntimeException('Unable to write isolated request data.'); }
        try { return requestWorkbench($path); }
        finally { unlink($path); }
    };
    $post=static function(string $action,string $token,string $reference='',string $target='',string $extensionSelection='') {
        return ['orchestrator_token'=>$token,'collector_profile'=>'all','reference'=>$reference,'target'=>$target,
            'preflightInput'=>'','planInput'=>'','trunk_mapping'=>'','extensionSelection'=>$extensionSelection,
            'mediaReference'=>'','mediaTarget'=>'','orchestrator_action'=>$action];
    };

    $html=$makeRequest('GET',[]);
    contractCheck(strpos($html,'id="orchestrator-workbench"')!==false && strpos($html,'Generate inspection command')!==false,'actual view renders initial workbench');
    contractCheck(strpos($html,'Capture')!==false && strpos($html,'Compare')!==false && strpos($html,'Reconcile')!==false && strpos($html,'Verify')!==false
        && strpos($html,'stage-capture')<strpos($html,'stage-compare') && strpos($html,'stage-compare')<strpos($html,'stage-reconcile') && strpos($html,'stage-reconcile')<strpos($html,'stage-verify'),
        'workbench presents Capture, Compare, Reconcile and Verify in order');
    contractCheck(strpos($html,'Capture this PBX')!==false
        && strpos($html,'current authenticated web process permissions')!==false
        && strpos($html,'Import reference capture (.json)')!==false
        && strpos($html,'Manual JSON and advanced reference options')!==false
        && strpos($html,'<details class="orchestrator-advanced"><summary>Technical details: alternative local CLI capture')!==false,
        'GUI capture is primary, reference import is obvious, and advanced options are secondary');
    contractCheck(strpos($html,'<option value="ringgroups"')!==false && strpos($html,'Ring groups</option>')!==false,
        'workbench exposes dedicated ringgroups capture and export profile');
    contractCheck(strpos($html,'<option value="ivr"')!==false && strpos($html,'IVRs</option>')!==false,
        'workbench exposes dedicated IVR capture and export profile');
    contractCheck(strpos($html,'<option value="queues"')!==false && strpos($html,'Queues</option>')!==false,
        'workbench exposes dedicated queues capture and export profile');
    contractCheck(strpos($html,'<option value="announcements"')!==false && strpos($html,'Announcements</option>')!==false,
        'workbench exposes dedicated announcements capture and export profile');
    contractCheck(strpos($html,'<option value="timeconditions"')!==false && strpos($html,'Time Conditions</option>')!==false,
        'workbench exposes dedicated Time Conditions capture and export profile');
    contractCheck(strpos($html,'<option value="recordings"')!==false && strpos($html,'Recordings</option>')!==false,
        'workbench exposes dedicated recordings capture and export profile');
    contractCheck(strpos($html,'Media Capture')!==false && strpos($html,'Validate and compare media manifests')!==false,
        'workbench exposes a separate media capture and comparison stage');
    contractCheck(strpos($html,'0.1.31')!==false && strpos($html,'approve_media_import')===false
        && strpos($html,'approve_recording_registration')===false,
        'initial workbench renders the 0.1.31 staged workflow without premature approvals');
    $css=(string)file_get_contents(dirname(__DIR__).'/assets/css/workbench.css');
    contractCheck(strpos($css,'#orchestrator-workbench .btn-primary')!==false
        && strpos($css,'#orchestrator-workbench .btn-primary:hover')!==false
        && strpos($css,'#orchestrator-workbench .btn-primary:focus-visible')!==false
        && strpos($css,'#orchestrator-workbench .btn-primary:disabled')!==false
        && strpos($css,'#orchestrator-workbench .btn-default:hover')!==false
        && strpos($css,'#orchestrator-workbench .btn-default:focus-visible')!==false
        && strpos($css,'#orchestrator-workbench .btn-default:disabled')!==false,
        'module-scoped primary and secondary button contrast covers normal, hover, focus and disabled states');
    contractCheck(strpos($css,'#5b2c83')===false && strpos($css,'#4b1f70')===false
        && strpos($css,'#35144f')===false && strpos($css,'#4c286d')===false
        && strpos($css,'#orchestrator-workbench .orchestrator-step')!==false
        && strpos($css,'background: #2e7d32')!==false && strpos($css,'#008577')!==false
        && strpos($css,'#00796b')!==false && strpos($css,'summary:focus-visible')!==false,
        'workbench accents use scoped teal and green with keyboard-visible expandable sections');
    contractCheck(strpos($html,'<details class="orchestrator-advanced"><summary>Alternative: generate a portable inspection script')!==false
        && strpos($html,'orchestrator-local-capture-command')!==false,'verbose script generation is secondary to local capture');
    contractCheck(strpos($html,'name="orchestrator_token" value="'.$csrf.'"')!==false,'initial render includes simulated session CSRF token');

    $html=$makeRequest('POST',$post('compare','invalid-token',$reference,$target));
    contractCheck(strpos($html,'Invalid request token.')!==false && strpos($html,'class="alert alert-danger"')!==false,'invalid CSRF request is rejected by actual view');
    contractCheck(strpos($html,'id="orchestrator-sections"')===false,'invalid CSRF request does not render comparison results');

    $html=$makeRequest('POST',$post('validate_reference',$csrf,$reference));
    contractCheck(strpos($html,'no known issues in collected sections')!==false,'valid synthetic capture imports through actual view and engine');
    contractCheck(strpos($html,'Download validated capture (.json)')!==false,'validated capture export is rendered');
    $ringgroups=(string)file_get_contents(__DIR__.'/fixtures/ringgroups.json');
    $html=$makeRequest('POST',$post('validate_reference',$csrf,$ringgroups));
    contractCheck(strpos($html,'local_recording_destination_references_require_review')!==false,
        'GUI reference import validation flags ringgroup local references');
    $ringgroupExportPost=$post('export_reference',$csrf,$ringgroups);
    $ringgroupExportPost['collector_profile']='ringgroups';
    $html=$makeRequest('POST',$ringgroupExportPost);
    $exportedHtml=html_entity_decode($html,ENT_QUOTES|ENT_HTML5,'UTF-8');
    contractCheck(strpos($exportedHtml,'Download validated capture (.json)')!==false
        && strpos($exportedHtml,'"profile":"ringgroups"')!==false,
        'GUI imports and exports ringgroups references using the dedicated profile');
    $ivr=(string)file_get_contents(__DIR__.'/fixtures/ivr.json');
    $ivrPost=$post('validate_reference',$csrf,$ivr);
    $ivrPost['collector_profile']='ivr';
    $html=$makeRequest('POST',$ivrPost);
    contractCheck(strpos($html,'local_recording_reference_requires_review')!==false
        && strpos($html,'local_destination_reference_requires_review')!==false,
        'GUI IVR import flags local recordings and destinations for review');
    $ivrExportPost=$post('export_reference',$csrf,$ivr);
    $ivrExportPost['collector_profile']='ivr';
    $html=$makeRequest('POST',$ivrExportPost);
    $ivrExportHtml=html_entity_decode($html,ENT_QUOTES|ENT_HTML5,'UTF-8');
    contractCheck(strpos($ivrExportHtml,'Download validated capture (.json)')!==false
        && strpos($ivrExportHtml,'"profile":"ivr"')!==false,
        'GUI exports IVR references using the dedicated profile');
    $ivrData=json_decode($ivr,true,16,JSON_THROW_ON_ERROR);
    $ivrData['sections']['ivr_entries'][0][2]='ext-local,999,1';
    $ivrData=signCapture($ivrData);
    $ivrComparePost=$post('compare',$csrf,$ivr,ConfigurationCapture::encode($ivrData));
    $ivrComparePost['collector_profile']='ivr';
    $html=$makeRequest('POST',$ivrComparePost);
    contractCheck(strpos($html,'ivr entries')!==false && strpos($html,'Review required')!==false,
        'GUI compares IVR selections and destinations through the shared engine');
    $queues=(string)file_get_contents(__DIR__.'/fixtures/queues.json');
    $queuePost=$post('validate_reference',$csrf,$queues);
    $queuePost['collector_profile']='queues';
    $html=$makeRequest('POST',$queuePost);
    contractCheck(strpos($html,'local_ivr_reference_requires_review')!==false
        && strpos($html,'local_destination_reference_requires_review')!==false
        && strpos($html,'local_callback_reference_requires_review')!==false
        && strpos($html,'local_announcement_reference_requires_review')!==false,
        'GUI queue import flags local references for review');
    $queueData=json_decode($queues,true,16,JSON_THROW_ON_ERROR);
    $queueData['sections']['queues'][0][5]='60';
    $queueData=signCapture($queueData);
    $queueComparePost=$post('compare',$csrf,$queues,ConfigurationCapture::encode($queueData));
    $queueComparePost['collector_profile']='queues';
    $html=$makeRequest('POST',$queueComparePost);
    contractCheck(strpos($html,'queues')!==false && strpos($html,'Review required')!==false,
        'GUI compares queue settings through the shared engine');
    $announcements=(string)file_get_contents(__DIR__.'/fixtures/announcements.json');
    $announcementPost=$post('validate_reference',$csrf,$announcements);
    $announcementPost['collector_profile']='announcements';
    $html=$makeRequest('POST',$announcementPost);
    contractCheck(strpos($html,'local_recording_reference_requires_review')!==false
        && strpos($html,'local_destination_reference_requires_review')!==false,
        'GUI announcement import flags recording and destination references');
    $announcementData=json_decode($announcements,true,16,JSON_THROW_ON_ERROR);
    $announcementData['sections']['announcements'][0][1]='changed.wav';
    $announcementData=signCapture($announcementData);
    $announcementComparePost=$post('compare',$csrf,$announcements,ConfigurationCapture::encode($announcementData));
    $announcementComparePost['collector_profile']='announcements';
    $html=$makeRequest('POST',$announcementComparePost);
    contractCheck(strpos($html,'announcements')!==false && strpos($html,'Review required')!==false,
        'GUI compares announcement settings through the shared engine');
    $timeconditions=(string)file_get_contents(__DIR__.'/fixtures/timeconditions.json');
    $timePost=$post('validate_reference',$csrf,$timeconditions);
    $timePost['collector_profile']='timeconditions';
    $html=$makeRequest('POST',$timePost);
    contractCheck(strpos($html,'local_timegroup_reference_requires_review')!==false
        && strpos($html,'local_calendar_reference_requires_review')!==false
        && strpos($html,'local_destination_reference_requires_review')!==false,
        'GUI Time Conditions import flags Time Group, calendar, and destination references');
    $timeData=json_decode($timeconditions,true,16,JSON_THROW_ON_ERROR);
    $timeData['sections']['timeconditions'][0][1]='mon-fri,08:00-17:00';
    $timeData=signCapture($timeData);
    $timeComparePost=$post('compare',$csrf,$timeconditions,ConfigurationCapture::encode($timeData));
    $timeComparePost['collector_profile']='timeconditions';
    $html=$makeRequest('POST',$timeComparePost);
    contractCheck(strpos($html,'timeconditions')!==false && strpos($html,'Review required')!==false,
        'GUI compares Time Condition and Time Group data through the shared engine');
    $recordings=(string)file_get_contents(__DIR__.'/fixtures/recordings.json');
    $recordingPost=$post('validate_reference',$csrf,$recordings);
    $recordingPost['collector_profile']='recordings';
    $html=$makeRequest('POST',$recordingPost);
    contractCheck(strpos($html,'recording_file_reference_requires_media_verification')!==false,
        'GUI recordings import flags filename references for later media verification');
    $recordingData=json_decode($recordings,true,16,JSON_THROW_ON_ERROR);
    $recordingData['sections']['recordings'][0][1]='custom/after-01&custom/after-03';
    $recordingData=signCapture($recordingData);
    $recordingComparePost=$post('compare',$csrf,$recordings,ConfigurationCapture::encode($recordingData));
    $recordingComparePost['collector_profile']='recordings';
    $html=$makeRequest('POST',$recordingComparePost);
    contractCheck(strpos($html,'recordings')!==false && strpos($html,'Review required')!==false,
        'GUI compares recordings metadata and ordered references through the shared engine');

    $mediaReferenceRoot=$temporaryDirectory.'/reference-varlib';
    $mediaTargetRoot=$temporaryDirectory.'/target-varlib';
    foreach ([$mediaReferenceRoot.'/sounds/en/custom',$mediaReferenceRoot.'/sounds/en_US/custom',
        $mediaTargetRoot.'/sounds/en/custom',$mediaTargetRoot.'/sounds/en_US/custom'] as $directory) {
        if (!mkdir($directory,0700,true)) { throw new RuntimeException('Unable to create synthetic sounds tree.'); }
    }
    foreach (['after-01'=>'source greeting','after-02'=>'after-hours choice'] as $name=>$bytes) {
        file_put_contents($mediaReferenceRoot.'/sounds/en/custom/'.$name.'.wav',$bytes);
    }
    foreach (['welcome-main'=>'main greeting','welcome-alt'=>'alternate greeting'] as $name=>$bytes) {
        file_put_contents($mediaReferenceRoot.'/sounds/en_US/custom/'.$name.'.wav',$bytes);
    }
    file_put_contents($mediaTargetRoot.'/sounds/en/custom/after-01.wav','changed greeting');
    if (!symlink($mediaTargetRoot.'/sounds/en/custom/after-01.wav',$mediaTargetRoot.'/sounds/en_US/custom/welcome-main.wav')) {
        throw new RuntimeException('Unable to create synthetic unsafe media entry.');
    }
    file_put_contents($mediaTargetRoot.'/sounds/en_US/custom/welcome-alt.wav','alternate greeting');
    $targetRecordingsData=json_decode($recordings,true,16,JSON_THROW_ON_ERROR);
    $targetRecordingsData['sections']['recordings'][]=['Target Extra','custom/extra','Additional target greeting','0','en'];
    $targetRecordings=ConfigurationCapture::encode(signCapture($targetRecordingsData));
    file_put_contents($mediaTargetRoot.'/sounds/en/custom/extra.wav','additional target greeting');
    $referenceEnvelope=(new RecordingMediaCaptureWorkflow())->build($recordings,$mediaReferenceRoot.'/sounds',['en','en_US'],['wav']);
    $referenceEnvelopeJson=ConfigurationCapture::encode($referenceEnvelope);
    $captureMediaPost=$post('capture_media_target',$csrf,$recordings,$targetRecordings);
    $captureMediaPost['media_languages']='en,en_US';
    $captureMediaPost['media_formats']='wav';
    $targetIdsData=['schema'=>2,'platform'=>'freepbx-config','profile'=>'recording_ids',
        'source'=>$targetRecordingsData['source'],'captured_at'=>$targetRecordingsData['captured_at'],
        'database_family'=>'MariaDB','sections'=>['framework'=>$targetRecordingsData['sections']['framework'],
            'pending_reload'=>$targetRecordingsData['sections']['pending_reload'],
            'recording_ids'=>[['805','After Hours'],['806','Welcome'],['807','Target Extra']]],'hashes'=>[]];
    $targetIds=ConfigurationCapture::encode(signCapture($targetIdsData));
    $html=$makeRequest('POST',$captureMediaPost,['capture_json'=>$targetRecordings,'id_capture_json'=>$targetIds,'astvarlibdir'=>$mediaTargetRoot]);
    contractCheck(strpos($html,'Media capture completed using current web process permissions.')!==false
        && strpos($html,'Download media envelope')!==false
        && strpos($html,$mediaTargetRoot)===false,
        'workbench creates and offers a local media envelope without exposing filesystem paths');
    preg_match('/<textarea id="orchestrator-media-target-export" hidden readonly>(.*?)<\/textarea>/s',$html,$mediaExportMatch);
    $targetEnvelopeJson=htmlspecialchars_decode($mediaExportMatch[1]??'',ENT_QUOTES);
    $targetEnvelope=json_decode($targetEnvelopeJson,true,32,JSON_THROW_ON_ERROR);
    contractCheck($targetEnvelopeJson!=='' && $targetEnvelope['schema']===1
        && count($targetEnvelope['media_manifest']['recording_ids']['items'])===3
        && isset($targetEnvelope['recording_id_capture']),
        'local media download contains a schema-1 envelope with bound ID map and capture evidence');
    $exportMediaPost=$post('export_media_archive',$csrf,$recordings,$targetRecordings);
    $exportMediaPost['mediaTarget']=$targetEnvelopeJson;
    $exportMediaPost['media_recordings']=['After Hours'];
    $exportMediaPost['authorize_audio_export']='yes';
    $exportHtml=$makeRequest('POST',$exportMediaPost,['capture_json'=>$targetRecordings,'id_capture_json'=>$targetIds,
        'astvarlibdir'=>$mediaTargetRoot]);
    contractCheck(strpos($exportHtml,'Authorised custom recording archive created')!==false
        && strpos($exportHtml,'Download custom recording ZIP')!==false
        && strpos($exportHtml,$mediaTargetRoot)===false && strpos($exportHtml,'synthetic after-01')===false,
        'authorised export stages a session-bound ZIP without embedding audio or paths in HTML');
    preg_match('/name="mediaArchiveName" value="([a-z0-9.-]+\.zip)"/',$exportHtml,$archiveNameMatch);
    $archiveName=$archiveNameMatch[1]??'';
    $downloadPost=$post('download_media_archive',$csrf,$recordings,$targetRecordings);
    $downloadPost['mediaArchiveName']=$archiveName;
    contractCheck($archiveName!=='' && preg_match('/^export-[a-f0-9]{48}\.zip$/D',$archiveName)===1,
        'export download uses an opaque random session archive identifier');
    $sessionBytes=(string)file_get_contents($temporaryDirectory.'/sess_'.$sessionId);
    contractCheck(strpos($sessionBytes,'synthetic after-01')===false && strpos($sessionBytes,'audio/')===false,
        'session state carries archive metadata only and never audio payload bytes');
    contractCheck(strpos($exportHtml,'value="'.$mediaTargetRoot)===false
        && strpos($exportHtml,$mediaTargetRoot)===false,
        'session HTML exposes no temporary server archive or sounds paths');
    $stagedPlan=['kind'=>'test_plan','created_at'=>time(),'files'=>[['sha256'=>str_repeat('a',64)]]];
    $storeContract=new \FreePBX\modules\Orchestrator\Engine\WorkbenchMediaArchiveStore();
    $privateWorkspace=$storeContract->directory(hash('sha256',$sessionId."\0".$csrf));
    $privateArchive=$storeContract->newArchivePath($privateWorkspace,'upload');
    file_put_contents($privateArchive,'synthetic staged ZIP placeholder'); chmod($privateArchive,0600);
    $privateArchiveName=basename($privateArchive);
    $storeContract->saveWorkflow($privateWorkspace,$privateArchiveName,['archive_name'=>$privateArchiveName,
        'created_at'=>time(),'stage'=>'media_review','media_plan'=>$stagedPlan]);
    $storedWorkflow=$storeContract->loadWorkflow($privateWorkspace,$privateArchiveName);
    $sessionBytes=(string)file_get_contents($temporaryDirectory.'/sess_'.$sessionId);
    contractCheck(($storedWorkflow['media_plan']['files'][0]['sha256']??null)===str_repeat('a',64)
        && strpos($sessionBytes,'test_plan')===false && strpos($sessionBytes,'sha256')===false,
        'sealed workflow state persists in a private sidecar rather than PHP session data');
    $wrongWorkspace=$storeContract->directory(hash('sha256','other-session'));
    try { $storeContract->loadWorkflow($wrongWorkspace,$privateArchiveName); contractCheck(false,'session sidecar isolation'); }
    catch (InvalidArgumentException $expected) { contractCheck(true,'workflow sidecar is isolated to its private session workspace'); }
    $storeContract->delete($privateWorkspace,$privateArchiveName);
    contractCheck(!file_exists(substr($privateArchive,0,-4).'.state'),'discard removes both staged archive and workflow sidecar');
    $expiredArchive=$storeContract->newArchivePath($privateWorkspace,'upload');
    file_put_contents($expiredArchive,'expired'); chmod($expiredArchive,0600);
    $expiredName=basename($expiredArchive);
    $storeContract->saveWorkflow($privateWorkspace,$expiredName,['archive_name'=>$expiredName,'created_at'=>time()-601,'stage'=>'media_review']);
    touch($expiredArchive,time()-601); touch(substr($expiredArchive,0,-4).'.state',time()-601);
    $storeContract->directory(hash('sha256',$sessionId."\0".$csrf));
    contractCheck(!file_exists($expiredArchive) && !file_exists(substr($expiredArchive,0,-4).'.state'),
        'expired archives and workflow sidecars are pruned securely');
    try { $storeContract->storeUpload('/etc/hosts',UPLOAD_ERR_OK,filesize('/etc/hosts'),$privateWorkspace); contractCheck(false,'arbitrary path upload rejection'); }
    catch (InvalidArgumentException $expected) { contractCheck(true,'archive store rejects arbitrary server paths even with a valid-looking upload status'); }
    $wrongSessionId='wbcontract'.bin2hex(random_bytes(8));
    $wrongSessionDownload=$makeRequest('POST',$downloadPost,['capture_json'=>$targetRecordings,'id_capture_json'=>$targetIds,
        'astvarlibdir'=>$mediaTargetRoot,'session_id'=>$wrongSessionId]);
    contractCheck(strpos($wrongSessionDownload,'Session media archive is unavailable.')!==false,
        'archive download is isolated to the session that created it');
    $downloadedArchive=$makeRequest('POST',$downloadPost,['capture_json'=>$targetRecordings,'id_capture_json'=>$targetIds,
        'astvarlibdir'=>$mediaTargetRoot]);
    $downloadedArchivePath=$temporaryDirectory.'/workbench-export.zip';
    file_put_contents($downloadedArchivePath,$downloadedArchive);
    $downloadInspection=(new \FreePBX\modules\Orchestrator\Engine\RecordingMediaArchiveInspector())->inspect($downloadedArchivePath);
    contractCheck($downloadInspection['status']==='archive_valid' && $downloadInspection['files']>=3
        && strpos($downloadedArchive,'<div')===false,
        'one-time authenticated response streams a valid ZIP rather than rendering audio in a page');
    $repeatedDownload=$makeRequest('POST',$downloadPost,['capture_json'=>$targetRecordings,'id_capture_json'=>$targetIds,
        'astvarlibdir'=>$mediaTargetRoot]);
    contractCheck(strpos($repeatedDownload,'Session media archive is unavailable.')!==false,
        'session-bound export download is one-time and cannot be replayed');
    $fakeUpload=$temporaryDirectory.'/not-uploaded.zip';
    file_put_contents($fakeUpload,$downloadedArchive);
    $uploadPost=$post('upload_media_archive',$csrf,$recordings,$targetRecordings);
    $uploadHtml=$makeRequest('POST',$uploadPost,['capture_json'=>$targetRecordings,'astvarlibdir'=>$mediaTargetRoot,
        'files'=>['media_archive'=>['tmp_name'=>$fakeUpload,'error'=>UPLOAD_ERR_OK,'size'=>filesize($fakeUpload)]]]);
    contractCheck(strpos($uploadHtml,'Choose one uploaded media ZIP file.')!==false,
        'ZIP upload rejects arbitrary server paths that are not HTTP-uploaded files');
    $stagedApproval=$post('approve_media_import',$csrf,$recordings,$targetRecordings);
    $stagedApproval['approved_media_plan']=str_repeat('a',64);
    $stagedApproval['confirm_media_install']='yes';
    $approvalWithoutStage=$makeRequest('POST',$stagedApproval,['capture_json'=>$targetRecordings,'astvarlibdir'=>$mediaTargetRoot]);
    contractCheck(strpos($approvalWithoutStage,'No active sealed media plan is awaiting approval.')!==false,
        'media execution approval is rejected without a session-bound staged plan');
    $registrationApproval=$post('approve_recording_registration',$csrf,$recordings,$targetRecordings);
    $registrationApproval['approved_registration_plan']=str_repeat('b',64);
    $registrationApproval['confirm_recording_registration']='yes';
    $registrationWithoutStage=$makeRequest('POST',$registrationApproval,['capture_json'=>$targetRecordings,'astvarlibdir'=>$mediaTargetRoot]);
    contractCheck(strpos($registrationWithoutStage,'No active registration plan is awaiting approval.')!==false,
        'registration approval is rejected without a separately staged registration plan');
    $workbenchSource=(string)file_get_contents(dirname(__DIR__).'/views/workbench.php');
    contractCheck(strpos($workbenchSource,'name="media_archive"')!==false
        && strpos($workbenchSource,'Validate ZIP and prepare review-only plan')!==false
        && strpos($workbenchSource,'Uploaded archive validated and retained privately')!==false
        && strpos($workbenchSource,"case 'approve_media_import'")!==false
        && strpos($workbenchSource,"case 'approve_recording_registration'")!==false
        && strpos($workbenchSource,"case 'upload_media_archive'")!==false
        && strpos($workbenchSource,"case 'download_media_archive'")!==false,
        'workbench provides staged ZIP review and separately gated execution controls');
    contractCheck(strpos($workbenchSource,'empty($mediaImportPlan[\'conflicting_files\'])')!==false
        && strpos($workbenchSource,'empty($mediaImportPlan[\'unverifiable_files\'])')!==false
        && strpos($workbenchSource,'confirm_media_install')!==false
        && strpos($workbenchSource,'confirm_recording_registration')!==false,
        'media and registration approvals require separate explicit confirmation and block unsafe media plans');
    contractCheck(strpos($workbenchSource,"'already_matching'")!==false
        && strpos($workbenchSource,"'eligible_for_creation'")!==false
        && strpos($workbenchSource,"['conflicting_files']")!==false
        && strpos($workbenchSource,"['unverifiable_files']")!==false
        && strpos($workbenchSource,'$mediaImportPlan')!==false,
        'workbench result renderer has explicit branches for matching, missing, conflicting, and unverifiable classifications');
    $unapprovedPost=$post('export_media_archive',$csrf,$recordings,$targetRecordings);
    $unapprovedPost['mediaTarget']=$targetEnvelopeJson;
    $unapprovedPost['media_recordings']=['After Hours'];
    $unapprovedHtml=$makeRequest('POST',$unapprovedPost,['capture_json'=>$targetRecordings,'astvarlibdir'=>$mediaTargetRoot]);
    contractCheck(strpos($unapprovedHtml,'Explicit audio export authorisation is required.')!==false,
        'workbench audio export is blocked unless explicit authorisation is selected');
    $compareMediaPost=$post('compare_media',$csrf,$recordings,$targetRecordings);
    $compareMediaPost['mediaReference']=$referenceEnvelopeJson;
    $compareMediaPost['mediaTarget']=$targetEnvelopeJson;
    $html=$makeRequest('POST',$compareMediaPost);
    contractCheck(strpos($html,'id="orchestrator-media-results"')!==false
        && strpos($html,'different')!==false && strpos($html,'missing')!==false && strpos($html,'unverifiable')!==false && strpos($html,'matching')!==false,
        'workbench validates bound manifests and renders matching, missing, different, and unverifiable media statuses');
    contractCheck(strpos($html,'Target Extra')!==false && strpos($html,'no deletion proposed.')!==false
        && strpos($html,'No audio files were transferred, imported, or changed.')!==false,
        'media comparison preserves target-only media and clearly states no audio modification');
    $brokenMediaEnvelope=json_decode($targetEnvelopeJson,true,32,JSON_THROW_ON_ERROR);
    $brokenMediaEnvelope['configuration_capture']['source']='different-source';
    $brokenMediaPost=$compareMediaPost;
    $brokenMediaPost['mediaTarget']=ConfigurationCapture::encode($brokenMediaEnvelope);
    $html=$makeRequest('POST',$brokenMediaPost);
    contractCheck(strpos($html,'not bound to the associated configuration capture')!==false
        && strpos($html,'id="orchestrator-media-results"')===false,
        'workbench rejects an envelope detached from its associated configuration capture');
    $unsafeMediaData=json_decode($recordings,true,16,JSON_THROW_ON_ERROR);
    $unsafeMediaData['sections']['recordings'][0][0]='<script>alert(1)</script>';
    $unsafeMediaCapture=ConfigurationCapture::encode(signCapture($unsafeMediaData));
    $unsafeMediaEnvelope=(new RecordingMediaCaptureWorkflow())->build($unsafeMediaCapture,$mediaReferenceRoot.'/sounds',['en','en_US'],['wav']);
    $unsafeMediaPost=$post('compare_media',$csrf,$unsafeMediaCapture,$unsafeMediaCapture);
    $unsafeMediaPost['mediaReference']=ConfigurationCapture::encode($unsafeMediaEnvelope);
    $unsafeMediaPost['mediaTarget']=ConfigurationCapture::encode($unsafeMediaEnvelope);
    $html=$makeRequest('POST',$unsafeMediaPost);
    contractCheck(strpos($html,'<script>alert(1)</script>')===false && strpos($html,'&lt;script&gt;alert(1)&lt;/script&gt;')!==false,
        'media comparison escapes imported recording labels and references');
    $captureMediaPost['orchestrator_token']='invalid-token';
    $html=$makeRequest('POST',$captureMediaPost,['capture_json'=>$targetRecordings,'astvarlibdir'=>$mediaTargetRoot]);
    contractCheck(strpos($html,'Invalid request token.')!==false && strpos($html,'Download media envelope')===false,
        'local media capture requires existing authenticated session CSRF validation');
    $stagedApproval=$post('approve_media_import',$csrf,$recordings,$targetRecordings);
    $stagedApproval['orchestrator_token']='invalid-token';
    $stagedApprovalHtml=$makeRequest('POST',$stagedApproval,['capture_json'=>$targetRecordings,'astvarlibdir'=>$mediaTargetRoot]);
    contractCheck(strpos($stagedApprovalHtml,'Invalid request token.')!==false,
        'staged media approval remains protected by the existing CSRF token');

    $html=$makeRequest('POST',$post('compare',$csrf,$reference,$target));
    contractCheck(strpos($html,'Example Domestic')!==false && strpos($html,'Target Only')!==false
        && strpos($html,'<th>Missing</th><th>Unexpected</th>')!==false,'actual view compares synthetic captures through shared engine');

    foreach ([
        ['compare','','','Reference capture is missing.'],
        ['compare',$reference,'','Target capture is missing.'],
        ['compare','{ malformed',$target,'Reference capture contains malformed JSON.'],
        ['compare',$reference,'{ malformed','Target capture contains malformed JSON.'],
        ['reconcile','','','Reference capture is missing.'],
        ['reconcile',$reference,'','Target capture is missing.'],
        ['reconcile','{ malformed',$target,'Reference capture contains malformed JSON.'],
        ['reconcile',$reference,'{ malformed','Target capture contains malformed JSON.'],
    ] as [$action,$invalidReference,$invalidTarget,$message]) {
        $html=$makeRequest('POST',$post($action,$csrf,$invalidReference,$invalidTarget));
        contractCheck(strpos($html,$message)!==false && strpos($html,'Syntax error')===false
            && strpos($html,'Malformed UTF-8')===false,
            ucfirst($action).' reports actionable context for '.strtolower(substr($message,0,strpos($message,' capture'))).' capture errors');
        foreach (['reference'=>$invalidReference,'target'=>$invalidTarget] as $role=>$value) {
            if ($value==='') { continue; }
            $marker=$value[0]==='{' && strpos($value,'malformed')!==false?'{ malformed':json_decode($value,true,16,JSON_THROW_ON_ERROR)['source'];
            $inputPosition=strpos($html,'name="'.$role.'"');
            $valuePosition=strpos($html,htmlspecialchars($marker,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'));
            contractCheck($inputPosition!==false && $valuePosition!==false && $valuePosition>$inputPosition,'invalid '.$action.' '.$role.' input is retained');
        }
    }

    $html=$makeRequest('POST',$post('reconcile',$csrf,$extensionReference,$target));
    contractCheck(strpos($html,'Download typed plan')!==false && strpos($html,'candidate operations')!==false,'actual view renders reconciliation plan from synthetic captures');
    contractCheck(strpos($html,'Corrective execution is disabled.')!==false,'rendered plan preserves no-write safeguard');
    contractCheck(strpos($html,'<details class="orchestrator-advanced"><summary>Inspect typed plan and checksums')!==false
        && strpos($html,'<details class="orchestrator-advanced"><summary>Inspect raw evidence and action candidates')!==false,
        'plan commands, checksums and raw evidence are expandable');

    $broaderReference=(new OrchestrationEngine())->import($target);
    $broaderReference['sections']['extensions'][]=['910','Selective User A','','novm'];
    $broaderReference['sections']['devices'][]=['910','pjsip','910','fixed','',''];
    $broaderReference['sections']['extensions'][]=['920','Selective User B','','novm'];
    $broaderReference['sections']['devices'][]=['920','pjsip','920','fixed','',''];
    $broaderReference=signCapture($broaderReference);
    $broaderReferenceJson=ConfigurationCapture::encode($broaderReference);
    $html=$makeRequest('POST',$post('reconcile',$csrf,$broaderReferenceJson,$target));
    contractCheck(strpos($html,'orchestrator-extension-selection')!==false
        && strpos($html,'910 — Selective User A')!==false && strpos($html,'920 — Selective User B')!==false,
        'full reconciliation offers only eligible missing PJSIP extension choices');
    $html=$makeRequest('POST',$post('isolate_extension',$csrf,$broaderReferenceJson,$target,'910'));
    contractCheck(strpos($html,'Download isolated plan')!==false
        && strpos($html,'fwconsole orchestrator preflight-create orchestrator-isolated-extension-plan.json')!==false
        && strpos($html,'Selected User A')===false,
        'server revalidates selection and renders isolated plan download and fresh preflight instructions');
    preg_match('/<textarea id="orchestrator-plan-export" hidden readonly>(.*?)<\/textarea>/s',$html,$planMatch);
    $isolatedPlan=json_decode(htmlspecialchars_decode($planMatch[1]??'',ENT_QUOTES),true,20,JSON_THROW_ON_ERROR);
    contractCheck(count($isolatedPlan['candidates']??[])===2 && count($isolatedPlan['deferred_operations']??[])===2
        && $isolatedPlan['candidates'][0]['desired'][0]==='910',
        'GUI isolated result contains only selected pair and lists deferred operations');
    $html=$makeRequest('POST',$post('isolate_extension','invalid-token',$broaderReferenceJson,$target,'910'));
    contractCheck(strpos($html,'Invalid request token.')!==false && strpos($html,'Download isolated plan')===false,
        'selective isolation requires the existing valid CSRF token');
    $html=$makeRequest('POST',$post('isolate_extension',$csrf,$broaderReferenceJson,$target,'100'));
    contractCheck(strpos($html,'class="alert alert-danger"')!==false
        && strpos($html,'Download isolated plan')===false,'GUI rejects forged ineligible selection server-side');

    $existingTarget=$target;
    $html=$makeRequest('POST',$post('capture_target',$csrf,$reference,$existingTarget),['capture_json'=>$extensionReference]);
    contractCheck(strpos($html,'class="alert alert-success orchestrator-capture-success" role="status">Capture successful.')!==false
        && strpos($html,'name="reference" class="form-control orchestrator-drop" rows="8" spellcheck="false" placeholder="Paste reference JSON or drop a capture file">'.htmlspecialchars($reference,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'))!==false,
        'successful local capture preserves imported reference');
    contractCheck(strpos($html,'name="target" class="form-control orchestrator-drop" rows="8" spellcheck="false" placeholder="Paste JSON here or drop a capture file">'.htmlspecialchars($extensionReference,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'))!==false
        && strpos($html,'Capture this PBX</button>')<strpos($html,'Download configuration capture</button>'),
        'successful local capture populates target and places download beside capture action');

    $html=$makeRequest('POST',$post('capture_target',$csrf,$reference,$existingTarget),['capture_json'=>$extensionReference,'capture_failure'=>true]);
    contractCheck(strpos($html,'Synthetic local capture failure.')!==false
        && strpos($html,'name="target" class="form-control orchestrator-drop" rows="8" spellcheck="false" placeholder="Paste JSON here or drop a capture file">'.htmlspecialchars($existingTarget,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'))!==false
        && strpos($html,'Download configuration capture</button>')===false,'capture failure preserves existing target and does not offer a partial download');

    $invalidProfile=$post('capture_target',$csrf,$reference,$existingTarget);
    $invalidProfile['collector_profile']='unregistered';
    $html=$makeRequest('POST',$invalidProfile,['capture_json'=>$extensionReference]);
    contractCheck(strpos($html,'Unknown inspection profile.')!==false && strpos($html,'Download validated capture (.json)')===false,
        'local capture rejects an unregistered profile before collector invocation');

    $html=$makeRequest('POST',$post('capture_target','invalid-token',$reference,$existingTarget),['capture_json'=>$extensionReference]);
    contractCheck(strpos($html,'Invalid request token.')!==false && strpos($html,'Download validated capture (.json)')===false,
        'local capture requires the existing valid CSRF token');

    $unsafe=signCapture(json_decode($reference,true,16,JSON_THROW_ON_ERROR));
    $unsafe['sections']['extensions'][0][1]='<script>alert(1)</script>';
    $unsafe=signCapture($unsafe);
    $unsafeJson=ConfigurationCapture::encode($unsafe);
    $html=$makeRequest('POST',$post('validate_reference',$csrf,$unsafeJson));
    contractCheck(strpos($html,'<script>alert(1)</script>')===false && strpos($html,'&lt;script&gt;alert(1)&lt;/script&gt;')!==false,'imported content is escaped by actual view');

    echo "$checks workbench integration checks passed; no FreePBX or database required.\n";
} finally {
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporaryDirectory,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $path) { $path->isDir()&&!$path->isLink()?rmdir($path->getPathname()):unlink($path->getPathname()); }
    rmdir($temporaryDirectory);
}
