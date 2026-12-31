<?php
if (!defined('FREEPBX_IS_AUTH') || !isset($engine)) {
    http_response_code(403);
    exit('No direct access allowed');
}
use FreePBX\modules\Orchestrator\Engine\CommandCompiler;
use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaCaptureWorkflow;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaManifest;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaComparison;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaArchive;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaArchiveInspector;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaImportPlanner;
use FreePBX\modules\Orchestrator\Engine\WorkbenchMediaArchiveStore;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaImportExecutor;
use FreePBX\modules\Orchestrator\Engine\RecordingRegistrationPlanner;
use FreePBX\modules\Orchestrator\Engine\RecordingRegistrationExecutor;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaIdMapper;
require_once dirname(__DIR__).'/Engine/OrchestrationEngine.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaCaptureWorkflow.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaManifest.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaComparison.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaArchive.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaArchiveInspector.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaImportPlanner.php';
require_once dirname(__DIR__).'/Engine/WorkbenchMediaArchiveStore.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaImportExecutor.php';
require_once dirname(__DIR__).'/Engine/RecordingRegistrationExecutor.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaIdMapper.php';
$escape=static function(string $value):string { return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); };
$reference=''; $target=''; $preflightInput=''; $planInput=''; $mapping=''; $extensionSelection='';
$result=null; $error=''; $export=''; $notice=''; $profile='all'; $captureReady=false;
$mediaReference=''; $mediaTarget=''; $mediaTargetExport=''; $mediaTargetReady=false; $mediaResult=null;
$mediaImportPlan=null; $mediaArchiveName=''; $mediaExportReady=false; $mediaExportNames=[]; $mediaUploadName=''; $mediaDownloadPath=null; $mediaSourceMismatch=false;
if (session_status()!==PHP_SESSION_ACTIVE) { http_response_code(403); exit('Authenticated administration session required.'); }
if (!isset($_SESSION['orchestrator_csrf'])) { $_SESSION['orchestrator_csrf']=bin2hex(random_bytes(32)); }
$csrf=$_SESSION['orchestrator_csrf'];
$mediaWorkflow=$_SESSION['orchestrator_media_workflow']??null;
$mediaExecutionResult=null; $registrationPlan=null; $registrationResult=null; $recordingIdMapResult=null;
$mediaArchiveStore=new WorkbenchMediaArchiveStore();
$freepbxService=static function(string $name) {
  if (!class_exists('FreePBX') || !is_callable(['FreePBX','Create'])) {
    throw new RuntimeException('FreePBX service container is unavailable.');
  }
  try { $container=\FreePBX::Create(); }
  catch (Throwable $error) { throw new RuntimeException('FreePBX service container is unavailable.'); }
  if (!is_object($container)) { throw new RuntimeException('FreePBX service container is unavailable.'); }
  try { return $container->{$name}; }
  catch (Throwable $error) { throw new RuntimeException('Required FreePBX service is unavailable.'); }
};
$mediaWorkspaceId=hash('sha256',session_id()."\0".$csrf);
$mediaWorkspace=null;
if (!isset($_SESSION['orchestrator_media_archives']) || !is_array($_SESSION['orchestrator_media_archives'])) { $_SESSION['orchestrator_media_archives']=[]; }
if ($_SESSION['orchestrator_media_archives'] || is_array($mediaWorkflow)) { $mediaWorkspace=$mediaArchiveStore->directory($mediaWorkspaceId); }
if (is_array($mediaWorkflow) && (!is_int($mediaWorkflow['created_at']??null) || $mediaWorkflow['created_at']<time()-600)) {
  if (is_string($mediaWorkflow['archive_name']??null) && $mediaWorkspace!==null) { $mediaArchiveStore->delete($mediaWorkspace,$mediaWorkflow['archive_name']); }
  unset($_SESSION['orchestrator_media_workflow']); $mediaWorkflow=null;
}
if (is_array($mediaWorkflow) && $mediaWorkspace!==null) {
  try { $mediaWorkflow=$mediaArchiveStore->loadWorkflow($mediaWorkspace,$mediaWorkflow['archive_name']); }
  catch (Throwable $ignored) { $mediaWorkflow=null; unset($_SESSION['orchestrator_media_workflow']); }
  if (!is_array($mediaWorkflow) || !is_int($mediaWorkflow['created_at']??null) || $mediaWorkflow['created_at']<time()-600) {
    if (is_array($_SESSION['orchestrator_media_workflow']??null) && is_string($_SESSION['orchestrator_media_workflow']['archive_name']??null)) {
      $mediaArchiveStore->delete($mediaWorkspace,$_SESSION['orchestrator_media_workflow']['archive_name']);
    }
    unset($_SESSION['orchestrator_media_workflow']); $mediaWorkflow=null;
  }
}
if (is_array($mediaWorkflow) && isset($mediaWorkflow['media_plan']) && is_array($mediaWorkflow['media_plan'])) {
  $mediaImportPlan=$mediaWorkflow['media_plan'];
  $mediaSourceMismatch=!empty($mediaWorkflow['source_mismatch']);
}
foreach ($_SESSION['orchestrator_media_archives'] as $stagedName=>$stagedInfo) {
  if (!is_string($stagedName) || !is_array($stagedInfo) || !is_int($stagedInfo['created_at']??null)
      || $stagedInfo['created_at']<time()-600) {
    if (is_string($stagedName) && $mediaWorkspace!==null) { $mediaArchiveStore->delete($mediaWorkspace,$stagedName); }
    unset($_SESSION['orchestrator_media_archives'][$stagedName]);
  }
}
$validateCapture=static function(string $input,string $label) use ($engine):string {
  if (trim($input)==='') { throw new InvalidArgumentException($label.' capture is missing. Load or paste a valid JSON configuration capture before continuing.'); }
  try { json_decode($input,false,16,JSON_THROW_ON_ERROR); }
  catch (JsonException $error) {
    throw new InvalidArgumentException($label.' capture contains malformed JSON. Check the JSON syntax and try again.');
  }
  try { return ConfigurationCapture::encode($engine->import($input)); }
  catch (Throwable $error) { throw new InvalidArgumentException($label.' capture is invalid: '.$error->getMessage()); }
};
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST' && isset($_POST['orchestrator_action'])) {
    try {
        if (!is_string($_POST['orchestrator_token']??null) || !hash_equals($csrf,$_POST['orchestrator_token'])) { throw new InvalidArgumentException('Invalid request token.'); }
        $chosen=$_POST['collector_profile']??'all';
        if (!is_string($chosen) || !isset($engine->profiles()[$chosen])) { throw new InvalidArgumentException('Unknown inspection profile.'); }
        $profile=$chosen;
        foreach (['reference','target','preflightInput','planInput','extensionSelection','mediaReference','mediaTarget','mediaArchiveName'] as $field) {
            $value=$_POST[$field]??'';
            if (!is_string($value) || strlen($value)>CommandCompiler::MAX_BYTES) { throw new InvalidArgumentException('Configuration capture exceeds 2 MB.'); }
            ${$field}=$value;
        }
          if (isset($_POST['media_recordings'])) {
            if (!is_array($_POST['media_recordings']) || count($_POST['media_recordings'])>100) {
              throw new InvalidArgumentException('Recording export selection exceeds its limit.');
            }
            foreach ($_POST['media_recordings'] as $selectedName) {
              if (!is_string($selectedName) || strlen($selectedName)>512) { throw new InvalidArgumentException('Recording export selection is malformed.'); }
            }
            $mediaExportNames=$_POST['media_recordings'];
          }
        $mapping=$_POST['trunk_mapping']??'';
        if (!is_string($mapping) || strlen($mapping)>65536) { $mapping=''; throw new InvalidArgumentException('Role mapping exceeds 64 KB.'); }
        switch ($_POST['orchestrator_action']) {
            case 'generate': break;
            case 'capture_target':
              $target=$engine->capture($profile);
              $export=$target;
              $notice='';
              $captureReady=true;
              break;
            case 'capture_media_target':
              if (!is_string($_POST['media_languages']??null) || !is_string($_POST['media_formats']??null)) {
                throw new InvalidArgumentException('Choose valid media language and format selections.');
              }
              if (strlen($_POST['media_languages'])>120 || strlen($_POST['media_formats'])>32) {
                throw new InvalidArgumentException('Media language or format selections exceed their input limits.');
              }
              $languages=explode(',',$_POST['media_languages']);
              $formats=explode(',',$_POST['media_formats']);
              $config=$freepbxService('Config');
              if (!is_object($config) || !method_exists($config,'get')) { throw new RuntimeException('Local media configuration is unavailable.'); }
              $astVarLibDir=$config->get('ASTVARLIBDIR');
              if (!is_string($astVarLibDir) || $astVarLibDir==='' || strpos($astVarLibDir,"\0")!==false) {
                throw new RuntimeException('Local media configuration is unavailable.');
              }
              $recordingsCapture=$engine->capture('recordings');
              $recordingIdsCapture=$engine->capture('recording_ids');
              $workflow=new RecordingMediaCaptureWorkflow();
              $mediaEnvelope=$workflow->build($recordingsCapture,rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds',$languages,$formats,$recordingIdsCapture);
              $target=ConfigurationCapture::encode($mediaEnvelope['configuration_capture']);
              $mediaTargetExport=ConfigurationCapture::encode($mediaEnvelope);
              $mediaTarget=$mediaTargetExport;
              $mediaTargetReady=true;
              $notice='Media capture completed using current web process permissions. Audio files were not transferred or modified.';
              break;
            case 'compare_media':
              $validatedReference=$validateCapture($reference,'Reference');
              $validatedTarget=$validateCapture($target,'Target');
              $manifestReader=new RecordingMediaManifest();
              $sourceEnvelope=json_decode($mediaReference,false,32,JSON_THROW_ON_ERROR);
              $targetEnvelope=json_decode($mediaTarget,false,32,JSON_THROW_ON_ERROR);
              if (!($sourceEnvelope instanceof stdClass) || !($targetEnvelope instanceof stdClass)
                  || !isset($sourceEnvelope->schema,$sourceEnvelope->configuration_capture,$sourceEnvelope->media_manifest)
                  || !isset($targetEnvelope->schema,$targetEnvelope->configuration_capture,$targetEnvelope->media_manifest)
                  || $sourceEnvelope->schema!==1 || $targetEnvelope->schema!==1) {
                throw new InvalidArgumentException('Import a valid reference and target capture-media envelope.');
              }
              foreach ([[$sourceEnvelope,$validatedReference,'Reference'],[$targetEnvelope,$validatedTarget,'Target']] as [$envelope,$associatedCapture,$label]) {
                $embedded=$engine->import(json_encode($envelope->configuration_capture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
                $associated=$engine->import($associatedCapture);
                if ($embedded['source']!==$associated['source'] || $embedded['captured_at']!==$associated['captured_at']
                    || $embedded['profile']!=='recordings' || $associated['profile']!=='recordings'
                    || $embedded['hashes']['recordings']!==$associated['hashes']['recordings']) {
                  throw new InvalidArgumentException($label.' media envelope is not bound to the associated configuration capture.');
                }
              }
              $sourceManifest=$manifestReader->parse(json_encode($sourceEnvelope->media_manifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),$validatedReference);
              $targetManifest=$manifestReader->parse(json_encode($targetEnvelope->media_manifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),$validatedTarget);
              $mediaResult=(new RecordingMediaComparison())->compareManifests($sourceManifest,$targetManifest);
              break;
            case 'export_media_archive':
              if (($_POST['authorize_audio_export']??null)!=='yes') { throw new InvalidArgumentException('Explicit audio export authorisation is required.'); }
              $selected=$_POST['media_recordings']??null;
              if (!is_array($selected) || !$selected || count($selected)>100) { throw new InvalidArgumentException('Select 1 to 100 exact recordings for audio export.'); }
              $store=new WorkbenchMediaArchiveStore();
              $workspace=$mediaWorkspace??$store->directory($mediaWorkspaceId);
              $mediaWorkspace=$workspace;
              if (count($_SESSION['orchestrator_media_archives'])>=3) { throw new InvalidArgumentException('Download or expire a staged archive before creating another.'); }
              $mediaArchiveName=basename($store->newArchivePath($workspace,'export'));
              $config=$freepbxService('Config');
              if (!is_object($config) || !method_exists($config,'get')) { throw new RuntimeException('Local media configuration is unavailable.'); }
              $astVarLibDir=$config->get('ASTVARLIBDIR');
              if (!is_string($astVarLibDir) || $astVarLibDir==='' || strpos($astVarLibDir,"\0")!==false) { throw new RuntimeException('Local media configuration is unavailable.'); }
              (new RecordingMediaArchive())->export($mediaTarget,rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds',array_values($selected),$workspace.DIRECTORY_SEPARATOR.$mediaArchiveName,true);
              $_SESSION['orchestrator_media_archives'][$mediaArchiveName]=['created_at'=>time(),'purpose'=>'export'];
              $mediaExportReady=true;
              $notice='Authorised custom recording archive created in private session storage. Download it before leaving this page.';
              break;
            case 'upload_media_archive':
              $upload=$_FILES['media_archive']??null;
              if (!is_array($upload) || !is_string($upload['tmp_name']??null) || !is_int($upload['error']??null)
                  || !is_int($upload['size']??null) || !is_uploaded_file($upload['tmp_name'])) {
                throw new InvalidArgumentException('Choose one uploaded media ZIP file.');
              }
              if (!is_string($upload['name']??null) || strlen($upload['name'])>255
                  || strtolower(pathinfo($upload['name'],PATHINFO_EXTENSION))!=='zip') {
                throw new InvalidArgumentException('Upload a ZIP archive with a .zip filename.');
              }
              $store=new WorkbenchMediaArchiveStore();
              $workspace=$mediaWorkspace??$store->directory($mediaWorkspaceId);
              $mediaWorkspace=$workspace;
              $mediaUploadName=$store->storeUpload($upload['tmp_name'],$upload['error'],$upload['size'],$workspace);
              try {
                $inspection=(new RecordingMediaArchiveInspector())->inspect($store->resolve($workspace,$mediaUploadName));
                $config=$freepbxService('Config');
                if (!is_object($config) || !method_exists($config,'get')) { throw new RuntimeException('Local media configuration is unavailable.'); }
                $astVarLibDir=$config->get('ASTVARLIBDIR');
                if (!is_string($astVarLibDir) || $astVarLibDir==='' || strpos($astVarLibDir,"\0")!==false) { throw new RuntimeException('Local media configuration is unavailable.'); }
                $freshRecordings=$engine->capture('recordings');
                $freshParsed=$engine->import($freshRecordings);
                $inspectionCapture=$inspection['configuration_capture'];
                $mediaSourceMismatch=$freshParsed['source']!==$inspectionCapture['source'];
                $mediaImportPlan=(new RecordingMediaImportPlanner())->plan($store->resolve($workspace,$mediaUploadName),
                  rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds',$freshRecordings);
                $mediaWorkflow=['archive_name'=>$mediaUploadName,'created_at'=>time(),'stage'=>'media_review',
                  'media_plan'=>$mediaImportPlan,'registration_plan'=>null,'target_identity'=>$freshParsed['source'],
                  'source_mismatch'=>$mediaSourceMismatch];
                $store->saveWorkflow($workspace,$mediaUploadName,$mediaWorkflow);
                $_SESSION['orchestrator_media_workflow']=['archive_name'=>$mediaUploadName,'created_at'=>$mediaWorkflow['created_at']];
                $_SESSION['orchestrator_media_archives'][$mediaUploadName]=['created_at'=>time(),'purpose'=>'upload'];
                $notice='Uploaded archive validated and retained privately for ten minutes. Review the sealed plan before separately approving audio installation.';
              } catch (\Throwable $error) { $store->delete($workspace,$mediaUploadName); unset($_SESSION['orchestrator_media_archives'][$mediaUploadName]); throw $error; }
              $mediaUploadName='';
              break;
            case 'download_media_archive':
              $archiveName=$_POST['mediaArchiveName']??'';
              if (!is_string($archiveName) || !isset($_SESSION['orchestrator_media_archives'][$archiveName])) {
                throw new InvalidArgumentException('Session media archive is unavailable.');
              }
              $store=new WorkbenchMediaArchiveStore();
              $workspace=$mediaWorkspace??$store->directory($mediaWorkspaceId);
              $mediaWorkspace=$workspace;
              $mediaDownloadPath=$store->resolve($workspace,$archiveName);
              break;
            case 'approve_media_import':
              if (!is_array($mediaWorkflow) || ($mediaWorkflow['stage']??null)!=='media_review'
                  || !is_array($mediaWorkflow['media_plan']??null) || !is_string($_POST['approved_media_plan']??null)
                  || ($_POST['confirm_media_install']??null)!=='yes') {
                throw new InvalidArgumentException('No active sealed media plan is awaiting approval.');
              }
              $store=new WorkbenchMediaArchiveStore();
              $workspace=$mediaWorkspace??$store->directory($mediaWorkspaceId); $mediaWorkspace=$workspace;
              $archivePath=$store->resolve($workspace,$mediaWorkflow['archive_name']);
              (new RecordingMediaArchiveInspector())->inspect($archivePath);
              $config=$freepbxService('Config');
              if (!is_object($config) || !method_exists($config,'get')) { throw new RuntimeException('Local media configuration is unavailable.'); }
              $astVarLibDir=$config->get('ASTVARLIBDIR');
              if (!is_string($astVarLibDir) || $astVarLibDir==='' || strpos($astVarLibDir,"\0")!==false) { throw new RuntimeException('Local media configuration is unavailable.'); }
              $soundsDirectory=rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds';
              $freshRecordings=$engine->capture('recordings');
              $mediaExecutionResult=(new RecordingMediaImportExecutor())->execute($archivePath,$soundsDirectory,$freshRecordings,
                $mediaWorkflow['media_plan'],$_POST['approved_media_plan']);
              $mediaWorkflow['media_execution']=$mediaExecutionResult;
              if (($mediaExecutionResult['status']??null)==='completed') {
                try {
                  $registrationCapture=$engine->capture('recordings');
                  $mediaWorkflow['registration_plan']=(new RecordingRegistrationPlanner())->plan($archivePath,$soundsDirectory,$registrationCapture);
                  $mediaWorkflow['stage']='registration_review';
                  $notice='Approved media files were installed and checksum-verified. A separate System Recordings registration plan is ready for review.';
                } catch (Throwable $planningError) {
                  $mediaWorkflow['stage']='media_partial';
                  $notice='Audio installation completed and checksum-verified, but a fresh registration plan could not be prepared. No System Recordings were created.';
                }
              } else {
                $mediaWorkflow['stage']='media_partial';
                $notice='Media import did not complete fully. Review per-file outcomes; no recording rows were registered.';
              }
              $store->saveWorkflow($workspace,$mediaWorkflow['archive_name'],$mediaWorkflow);
              $_SESSION['orchestrator_media_workflow']=['archive_name'=>$mediaWorkflow['archive_name'],'created_at'=>$mediaWorkflow['created_at']];
              break;
            case 'approve_recording_registration':
              if (!is_array($mediaWorkflow) || ($mediaWorkflow['stage']??null)!=='registration_review'
                  || !is_array($mediaWorkflow['registration_plan']??null) || !is_string($_POST['approved_registration_plan']??null)
                  || ($_POST['confirm_recording_registration']??null)!=='yes') {
                throw new InvalidArgumentException('No active registration plan is awaiting approval.');
              }
              $store=new WorkbenchMediaArchiveStore();
              $workspace=$mediaWorkspace??$store->directory($mediaWorkspaceId); $mediaWorkspace=$workspace;
              $archivePath=$store->resolve($workspace,$mediaWorkflow['archive_name']);
              (new RecordingMediaArchiveInspector())->inspect($archivePath);
              $config=$freepbxService('Config');
              if (!is_object($config) || !method_exists($config,'get')) { throw new RuntimeException('Local media configuration is unavailable.'); }
              $astVarLibDir=$config->get('ASTVARLIBDIR');
              if (!is_string($astVarLibDir) || $astVarLibDir==='' || strpos($astVarLibDir,"\0")!==false) { throw new RuntimeException('Local media configuration is unavailable.'); }
              $targetCapture=$engine->capture('recordings');
              $recordingsApi=$freepbxService('Recordings');
              if (!is_object($recordingsApi) || !is_callable([$recordingsApi,'addRecording'])) {
                throw new RuntimeException('Native System Recordings service is unavailable.');
              }
              $registrationResult=(new RecordingRegistrationExecutor())->execute($archivePath,
                rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds',$targetCapture,
                $mediaWorkflow['registration_plan'],$_POST['approved_registration_plan'],$recordingsApi);
              $mediaWorkflow['registration_result']=$registrationResult;
              try {
                $freshCapture=$engine->capture('recordings'); $freshIds=$engine->capture('recording_ids');
                $mediaWorkflow['id_mapping']=(new RecordingMediaIdMapper())->map($archivePath,
                  rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds',$freshCapture,$freshIds);
              } catch (Throwable $mappingError) {
                $mediaWorkflow['id_mapping']=['status'=>'unresolved','mappings'=>[],
                  'unresolved'=>[['reason'=>'fresh_target_id_evidence_unavailable']],'conflicts'=>[],'configuration_modified'=>false];
              }
              $mediaWorkflow['stage']='completed';
              $store->saveWorkflow($workspace,$mediaWorkflow['archive_name'],$mediaWorkflow);
              $_SESSION['orchestrator_media_workflow']=['archive_name'=>$mediaWorkflow['archive_name'],'created_at'=>$mediaWorkflow['created_at']];
              $notice='System Recordings registration approval was processed. Review native API outcomes and source-to-target ID mappings; Apply Config was not triggered.';
              break;
            case 'discard_media_archive':
              if (!is_array($mediaWorkflow) || !is_string($mediaWorkflow['archive_name']??null)) {
                throw new InvalidArgumentException('No active media import workflow is available to discard.');
              }
              $store=new WorkbenchMediaArchiveStore();
              $workspace=$mediaWorkspace??$store->directory($mediaWorkspaceId); $mediaWorkspace=$workspace;
              $store->delete($workspace,$mediaWorkflow['archive_name']);
              unset($_SESSION['orchestrator_media_archives'][$mediaWorkflow['archive_name']]);
              unset($_SESSION['orchestrator_media_workflow']); $mediaWorkflow=null;
              $notice='The active uploaded archive and its approval plans were discarded.';
              break;
            case 'validate_reference': $result=$engine->validate($reference); $export=ConfigurationCapture::encode($engine->import($reference)); break;
            case 'validate_target': $result=$engine->validate($target); $export=ConfigurationCapture::encode($engine->import($target)); break;
            case 'export_reference': $export=ConfigurationCapture::encode($engine->exportSubset($reference,$profile)); break;
            case 'export_target': $export=ConfigurationCapture::encode($engine->exportSubset($target,$profile)); break;
            case 'compare':
            case 'verify':
              $validatedReference=$validateCapture($reference,'Reference');
              $validatedTarget=$validateCapture($target,'Target');
              $result=$engine->compare($validatedReference,$validatedTarget,$mapping);
              break;
            case 'reconcile':
              $validatedReference=$validateCapture($reference,'Reference');
              $validatedTarget=$validateCapture($target,'Target');
              $result=$engine->plan($validatedReference,$validatedTarget,$mapping);
              break;
            case 'isolate_extension':
              $validatedReference=$validateCapture($reference,'Reference');
              $validatedTarget=$validateCapture($target,'Target');
              if (!preg_match('/^[0-9]{1,20}$/D',$extensionSelection) || $extensionSelection==='0') {
                throw new InvalidArgumentException('Select a supported missing PJSIP extension.');
              }
              $targetCapture=$engine->import($validatedTarget);
              $fullPlan=$engine->plan($validatedReference,$validatedTarget,$mapping);
              $result=\FreePBX\modules\Orchestrator\Engine\NativeExtensionAdapter::isolateCreatePlan($fullPlan,$targetCapture,$extensionSelection);
              break;
            case 'verify_preflight': $result=$engine->verifyPreflight($target,$preflightInput); break;
            case 'verify_outcome': $result=$engine->verifyOutcome($planInput,$preflightInput); break;
            default: throw new InvalidArgumentException('Unrecognised action.');
        }
    } catch (Throwable $e) {
      $action=$_POST['orchestrator_action']??'';
      $mediaActions=['capture_media_target','compare_media','export_media_archive','upload_media_archive',
        'approve_media_import','approve_recording_registration','discard_media_archive'];
      if (in_array($action,$mediaActions,true) || $action==='download_media_archive') {
        if ($action==='download_media_archive') {
          $error='Session media archive is unavailable.';
        } else {
        $safeErrors=['Invalid request token.','Choose one uploaded media ZIP file.','Upload a ZIP archive with a .zip filename.',
          'Choose a valid media ZIP within the upload size limit.',
          'Session media archive is unavailable.','No active sealed media plan is awaiting approval.',
          'No active registration plan is awaiting approval.','No active media import workflow is available to discard.',
          'Explicit audio export authorisation is required.'];
        $error=in_array($e->getMessage(),$safeErrors,true)?$e->getMessage():
          ($action==='approve_media_import'?'Media approval could not proceed. The plan may be stale, the archive may have changed, or current process permissions may be insufficient. No overwrite or privilege escalation was attempted.':
          ($action==='approve_recording_registration'?'Registration approval could not proceed. The plan may be stale, native process permissions may be insufficient, or the archive/audio evidence may have changed. No privilege escalation or automatic reload was attempted.':
          (in_array($action,['compare_media','export_media_archive'],true)
            ?((strpos($e->getMessage(),'/')===false && strpos($e->getMessage(),'\\')===false)
              ?$e->getMessage():'Media capture or comparison failed validation. Check the selected manifests and local media configuration.')
            :'Media workflow validation failed. Check the uploaded archive and local media configuration.')));
          }
      } else {
        $error=$e->getMessage();
      }
    }
}
if ($mediaDownloadPath!==null) {
  $downloadName=basename($mediaDownloadPath);
  $downloadHandle=@fopen($mediaDownloadPath,'rb');
  if ($downloadHandle===false) { http_response_code(404); exit; }
  $stat=fstat($downloadHandle);
  if (!is_array($stat) || $stat['size']<1 || $stat['size']>WorkbenchMediaArchiveStore::MAX_ARCHIVE_BYTES) {
    fclose($downloadHandle); http_response_code(404); exit;
  }
  if (headers_sent()) { fclose($downloadHandle); http_response_code(500); exit; }
  while (ob_get_level()>0) { ob_end_clean(); }
  unset($_SESSION['orchestrator_media_archives'][$downloadName]);
  $mediaArchiveStore->delete($mediaWorkspace,$downloadName);
  session_write_close();
  header('Content-Type: application/zip');
  header('Content-Length: '.(string)$stat['size']);
  header('Content-Disposition: attachment; filename="orchestrator-recordings.zip"');
  header('Cache-Control: no-store, private');
  header('X-Content-Type-Options: nosniff');
  while (!feof($downloadHandle)) {
    $chunk=fread($downloadHandle,65536);
    if ($chunk===false || $chunk==='') { break; }
    echo $chunk;
    if (connection_aborted()) { break; }
  }
  fclose($downloadHandle);
  exit;
}
$referenceLoaded=false; $targetLoaded=false;
foreach (['reference'=>$reference,'target'=>$target] as $role=>$value) {
  if (trim($value)==='') { continue; }
  try { $engine->import($value); ${$role.'Loaded'}=true; }
  catch (Throwable $ignored) { ${$role.'Loaded'}=false; }
}
$manifest=$engine->collectManifest($profile);
$mediaSelectableRecordings=[];
try {
  $mediaEnvelopeDecoded=json_decode($mediaTarget,false,32,JSON_THROW_ON_ERROR);
  if ($mediaEnvelopeDecoded instanceof stdClass && isset($mediaEnvelopeDecoded->configuration_capture,$mediaEnvelopeDecoded->media_manifest)) {
    $boundManifest=(new RecordingMediaManifest())->parse(
      json_encode($mediaEnvelopeDecoded->media_manifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
      ConfigurationCapture::encode($engine->import(json_encode($mediaEnvelopeDecoded->configuration_capture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES))),
      isset($mediaEnvelopeDecoded->recording_id_capture)?json_encode($mediaEnvelopeDecoded->recording_id_capture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES):null);
    foreach ($boundManifest['recordings'] as $entry) {
      foreach ($entry['verification']['references'] as $reference) {
        if (strpos($reference['reference'],'custom/')!==0) { continue; }
        foreach ($reference['formats'] as $variant) {
          if (($variant['status']??null)==='available') { $mediaSelectableRecordings[]=$entry['displayname']; break 2; }
        }
      }
    }
  }
} catch (Throwable $ignored) { $mediaSelectableRecordings=[]; }
?>
<link rel="stylesheet" href="modules/orchestrator/assets/css/workbench.css">
<div class="container-fluid" id="orchestrator-workbench">
  <div class="orchestrator-header">
    <h1>Orchestrator <small>0.1.31 &middot; Development build</small></h1>
    <p class="lead">Capture, compare and safely plan PBX configuration changes.</p>
    <div class="alert alert-warning" role="status">Development only. No corrective writes or automatic Apply Config. Review every proposed action.</div>
  </div>
    <form method="post" action="" id="orchestrator-form" autocomplete="off" enctype="multipart/form-data">
      <input type="hidden" name="orchestrator_token" value="<?= $escape($csrf) ?>">
      <section class="panel panel-default orchestrator-stage" aria-labelledby="stage-capture">
        <div class="panel-heading"><span class="orchestrator-step">1</span><h2 id="stage-capture">Capture</h2><p>Collect and load the reference and target configurations.</p></div>
        <div class="panel-body">
          <div class="orchestrator-local-capture">
            <h3>Capture this local PBX</h3>
            <p>Use the target-panel action below to run the bounded read-only collector through this authenticated workbench. It runs with the existing web process permissions.</p>
          </div>
          <div class="orchestrator-capture-options">
            <label for="orchestrator-profile">Capture / export profile</label>
            <select class="form-control" name="collector_profile" id="orchestrator-profile">
            <?php foreach (['identity'=>'Identity and pending changes','extensions'=>'Extensions and devices','routing'=>'Routing and devices','ringgroups'=>'Ring groups','ivr'=>'IVRs','queues'=>'Queues','announcements'=>'Announcements','timeconditions'=>'Time Conditions','recordings'=>'Recordings','all'=>'All supported sections'] as $name=>$label): ?>
              <option value="<?= $escape($name) ?>" <?= $profile===$name?'selected':'' ?>><?= $escape($label) ?></option>
            <?php endforeach; ?>
            </select>
            <details class="orchestrator-advanced"><summary>Alternative: generate a portable inspection script</summary>
              <p>Use only when local CLI capture is unavailable. Review and run the read-only command on an isolated PBX. The wrapper verifies its PHP payload and lints it before execution. Keep capture output private.</p>
              <button class="btn btn-default" type="submit" name="orchestrator_action" value="generate">Generate inspection command</button>
              <label for="orchestrator-command">Portable inspection command</label>
              <textarea class="form-control" rows="7" id="orchestrator-command" readonly spellcheck="false"><?= $escape($manifest['command']) ?></textarea>
              <button class="btn btn-default" type="button" data-copy="orchestrator-command">Copy script</button>
              <button class="btn btn-default" type="button" data-download-command="orchestrator-command" data-filename="orchestrator-inspection.sh">Download script</button>
              <p class="help-block">Command SHA-256: <code><?= $escape($manifest['sha256']) ?></code> &middot; <?= (int)$manifest['bytes'] ?> bytes<br>Payload SHA-256: <code><?= $escape($manifest['payload_sha256']) ?></code></p>
            </details>
            <details class="orchestrator-advanced"><summary>Technical details: alternative local CLI capture</summary>
              <p>For capture from a shell instead, run the verified native FreePBX command. It does not execute through this web interface.</p>
              <div class="input-group orchestrator-cli-command"><textarea class="form-control" rows="1" id="orchestrator-local-capture-command" data-command-prefix="fwconsole orchestrator capture --profile=" readonly spellcheck="false">fwconsole orchestrator capture --profile=<?= $escape($profile) ?></textarea><span class="input-group-btn"><button class="btn btn-default" type="button" data-copy="orchestrator-local-capture-command">Copy command</button></span></div>
              <span id="orchestrator-copy-status" class="help-block" aria-live="polite"></span>
            </details>
          </div>
          <div class="row orchestrator-capture-row">
          <?php foreach (['reference'=>$reference,'target'=>$target] as $role=>$captureValue): ?>
            <div class="col-md-6"><div class="panel panel-info orchestrator-capture-panel">
              <div class="panel-heading"><strong><?= ucfirst($role) ?> PBX</strong><span class="orchestrator-capture-hint"><?= $role==='reference'?'Desired / source configuration':'Current / receiving configuration' ?></span></div>
              <div class="panel-body">
                  <?php if ($role==='target'): ?>
                    <div class="orchestrator-capture-actions">
                      <button class="btn btn-primary" type="submit" name="orchestrator_action" value="capture_target">Capture this PBX</button>
                      <?php if ($captureReady): ?>
                        <textarea id="orchestrator-export" hidden readonly><?= $escape($export) ?></textarea>
                        <button type="button" class="btn btn-default" id="orchestrator-download">Download configuration capture</button>
                      <?php endif; ?>
                    </div>
                    <p class="help-block">Runs the bounded read-only collector under the current authenticated web process permissions. No sudo or privilege escalation is used.</p>
                    <?php if ($captureReady): ?><p class="alert alert-success orchestrator-capture-success" role="status">Capture successful. The target configuration is ready to use.</p><?php endif; ?>
                  <?php endif; ?>
                <?php if ($role==='reference'): ?>
                  <div class="orchestrator-reference-import">
                    <label for="orchestrator-reference-file">Import reference capture (.json)</label>
                    <input type="file" accept=".json,application/json" id="orchestrator-reference-file" data-target="orchestrator-reference">
                    <p class="help-block">Choose or drop the desired/source PBX capture here. Maximum 2 MB.</p>
                    <details class="orchestrator-advanced"><summary>Manual JSON and advanced reference options</summary>
                      <label for="orchestrator-reference">Paste or edit reference capture JSON</label>
                      <textarea id="orchestrator-reference" name="reference" class="form-control orchestrator-drop" rows="8" spellcheck="false" placeholder="Paste reference JSON or drop a capture file"><?= $escape(is_string($captureValue)?$captureValue:'') ?></textarea>
                      <button class="btn btn-default" type="submit" name="orchestrator_action" value="validate_reference">Validate reference</button>
                      <button class="btn btn-default" type="submit" name="orchestrator_action" value="export_reference">Export selected profile</button>
                    </details>
                  </div>
                <?php else: ?>
                  <label for="orchestrator-target">Target capture JSON</label>
                  <textarea id="orchestrator-target" name="target" class="form-control orchestrator-drop" rows="8" spellcheck="false" placeholder="Paste JSON here or drop a capture file"><?= $escape(is_string($captureValue)?$captureValue:'') ?></textarea>
                  <label for="orchestrator-target-file">Or import a target JSON capture</label>
                  <input type="file" accept=".json,application/json" id="orchestrator-target-file" data-target="orchestrator-target">
                  <p class="help-block">Maximum 2 MB. Capture contents stay in this form until submitted.</p>
                  <button class="btn btn-default" type="submit" name="orchestrator_action" value="validate_target">Validate target</button>
                  <button class="btn btn-default" type="submit" name="orchestrator_action" value="export_target">Export selected profile</button>
                <?php endif; ?>
              </div></div></div>
          <?php endforeach; ?>
          </div>
      <p id="orchestrator-file-status" aria-live="polite"></p>
      <div id="orchestrator-capture-status" class="alert <?= $referenceLoaded && $targetLoaded?'alert-success':'alert-info' ?> orchestrator-capture-status" role="status">
        <?php if ($referenceLoaded && $targetLoaded): ?>Both reference and target captures are loaded and valid. Continue to <a href="#stage-compare">Compare</a>.<?php else: ?>
          <?php if (!$referenceLoaded && !$targetLoaded): ?>Load a reference and target capture to continue to Compare.
          <?php elseif (!$referenceLoaded): ?>Reference capture is not loaded. Import or paste it to continue to Compare.
          <?php else: ?>Target capture is not loaded. Import, paste, or capture this PBX to continue to Compare.<?php endif; ?>
        <?php endif; ?>
      </div>
        </div>
      </section>
      <section class="panel panel-default orchestrator-stage" aria-labelledby="stage-compare">
        <div class="panel-heading"><span class="orchestrator-step">2</span><h2 id="stage-compare">Compare</h2><p>Review collected sections and differences before planning.</p></div>
        <div class="panel-body"><p>Target-only configuration is preserved by default. Validate both captures in Stage 1 before comparing.</p>
          <button class="btn btn-primary" id="orchestrator-compare" type="submit" name="orchestrator_action" value="compare">Compare reference and target</button>
          <button class="btn btn-default" type="submit" name="orchestrator_action" value="verify">Verify after approved changes</button>
        </div>
      </section>
      <section class="panel panel-default orchestrator-stage" aria-labelledby="stage-media">
        <div class="panel-heading"><span class="orchestrator-step">M</span><h2 id="stage-media">Media Capture</h2><p>Verify local recording dependencies and compare bound media manifests.</p></div>
        <div class="panel-body">
          <div class="row">
            <div class="col-md-6">
              <label for="orchestrator-media-reference">Reference capture-media JSON envelope</label>
              <textarea class="form-control orchestrator-drop" id="orchestrator-media-reference" name="mediaReference" rows="7" spellcheck="false" placeholder="Import a capture-media envelope"><?= $escape($mediaReference) ?></textarea>
              <input type="file" accept=".json,application/json" data-target="orchestrator-media-reference" data-kind="media envelope" aria-label="Import reference capture-media envelope">
              <p class="help-block">Maximum 2 MB. Use the recordings-profile capture in the reference panel; importing this envelope fills it when empty.</p>
            </div>
            <div class="col-md-6">
              <label for="orchestrator-media-target">Target capture-media JSON envelope</label>
              <textarea class="form-control orchestrator-drop" id="orchestrator-media-target" name="mediaTarget" rows="7" spellcheck="false" placeholder="Capture locally or import a target envelope"><?= $escape($mediaTarget) ?></textarea>
              <div class="orchestrator-media-options">
                <label for="orchestrator-media-languages">Languages (comma-separated allowlist)</label>
                <input class="form-control" id="orchestrator-media-languages" name="media_languages" value="<?= $escape((string)($_POST['media_languages']??'en')) ?>" maxlength="120" autocomplete="off">
                <label for="orchestrator-media-formats">Formats (comma-separated allowlist)</label>
                <input class="form-control" id="orchestrator-media-formats" name="media_formats" value="<?= $escape((string)($_POST['media_formats']??'wav')) ?>" maxlength="32" autocomplete="off">
              </div>
              <button class="btn btn-primary" type="submit" name="orchestrator_action" value="capture_media_target">Capture local media</button>
              <?php if ($mediaTargetReady): ?>
                <textarea id="orchestrator-media-target-export" hidden readonly><?= $escape($mediaTargetExport) ?></textarea>
                <button class="btn btn-default" type="button" data-download-command="orchestrator-media-target-export" data-filename="orchestrator-capture-media.json">Download media envelope</button>
              <?php endif; ?>
              <p class="help-block">Uses only the local FreePBX sounds directory and current web process permissions. Audio is not copied, transferred, imported, or modified.</p>
            </div>
          </div>
          <button class="btn btn-primary" type="submit" name="orchestrator_action" value="compare_media">Validate and compare media manifests</button>
          <p class="help-block">Both recordings-profile configuration captures and both bound manifests are validated server-side before comparison. This stage does not alter audio or propose corrective operations.</p>
          <hr>
          <h3>Authorised custom recording archive export</h3>
          <p>Select exact recordings from the validated target envelope. Only available, verified <code>custom/</code> audio variants are included.</p>
          <?php if ($mediaSelectableRecordings): ?>
            <fieldset class="orchestrator-media-export-selection">
              <legend>Select recordings to export</legend>
              <?php foreach ($mediaSelectableRecordings as $index=>$displayname): ?>
                <div class="checkbox"><label><input type="checkbox" name="media_recordings[]" value="<?= $escape($displayname) ?>"> <?= $escape($displayname) ?></label></div>
              <?php endforeach; ?>
            </fieldset>
            <div class="checkbox"><label><input type="checkbox" name="authorize_audio_export" value="yes"> I explicitly authorise exporting selected audio into a private downloadable archive.</label></div>
            <button class="btn btn-default" type="submit" name="orchestrator_action" value="export_media_archive">Create authorised audio archive</button>
          <?php else: ?><p class="help-block">Capture or import a valid target media envelope before selecting recordings.</p><?php endif; ?>
          <?php if ($mediaExportReady && $mediaArchiveName!==''): ?>
            <div class="alert alert-success" role="status">Archive is staged privately for this session and will be removed after download or within 10 minutes.</div>
            <input type="hidden" name="mediaArchiveName" value="<?= htmlspecialchars($mediaArchiveName,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>">
            <button class="btn btn-primary" type="submit" name="orchestrator_action" value="download_media_archive">Download custom recording ZIP</button>
          <?php endif; ?>
          <hr>
          <h3>Review a target-side media import plan</h3>
          <p>Upload an exported Orchestrator ZIP. It is staged in private session-bound temporary storage for ten minutes, inspected before each operation and never extracted as an archive. Only opaque identifiers and timestamps are kept in PHP session data. Upload limit: <?= (int)round(WorkbenchMediaArchiveStore::MAX_ARCHIVE_BYTES/1048576) ?> MiB.</p>
          <input type="hidden" name="MAX_FILE_SIZE" value="<?= (int)WorkbenchMediaArchiveStore::MAX_ARCHIVE_BYTES ?>">
          <label for="orchestrator-media-archive-upload">Target-side ZIP upload</label>
          <input type="file" id="orchestrator-media-archive-upload" name="media_archive" accept=".zip,application/zip">
          <button class="btn btn-default" type="submit" name="orchestrator_action" value="upload_media_archive">Validate ZIP and prepare review-only plan</button>
          <?php if (is_array($mediaImportPlan)): ?>
            <div class="orchestrator-media-import-plan" id="orchestrator-media-import-plan">
              <h4>Media import plan &mdash; sealed for explicit review</h4>
              <p>Review every destination and checksum classification. Installation creates missing audio only; it never overwrites existing files, modifies dependent configuration, or reloads FreePBX.</p>
              <?php if ($mediaSourceMismatch): ?><p class="alert alert-warning">Archive source identity differs from this target. Review every destination and classification carefully.</p><?php endif; ?>
              <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Recording</th><th>Archive path</th><th>Target path</th><th>Result</th></tr></thead><tbody>
              <?php foreach ($mediaImportPlan['files'] as $plannedFile): ?>
                <tr><td><?= $escape($plannedFile['displayname']) ?></td><td><code><?= $escape($plannedFile['archive_path']) ?></code></td>
                  <td><code><?= $escape($plannedFile['destination']) ?></code></td>
                  <td><span class="label orchestrator-media-label orchestrator-media-<?= $escape($plannedFile['classification']) ?>"><?= $escape(str_replace('_',' ',$plannedFile['classification'])) ?></span></td></tr>
              <?php endforeach; ?></tbody></table></div>
              <p>Matching: <?= count(array_filter($mediaImportPlan['files'],static function($file){return $file['classification']==='already_matching';})) ?>;
                Missing/create candidates: <?= count(array_filter($mediaImportPlan['files'],static function($file){return $file['classification']==='eligible_for_creation';})) ?>;
                Conflicts: <?= count($mediaImportPlan['conflicting_files']) ?>;
                Unverifiable: <?= count($mediaImportPlan['unverifiable_files']) ?>.</p>
              <p class="help-block">Plan SHA-256: <code><?= $escape($mediaImportPlan['plan_sha256']) ?></code>. No archive bytes or audio payloads are stored in session data.</p>
                  <?php if (empty($mediaImportPlan['conflicting_files']) && empty($mediaImportPlan['unverifiable_files'])
                    && ($mediaWorkflow['stage']??null)==='media_review'): ?>
                <input type="hidden" name="approved_media_plan" value="<?= $escape($mediaImportPlan['plan_sha256']) ?>">
                <div class="checkbox"><label><input type="checkbox" name="confirm_media_install" value="yes" required> I approve installing only the missing files in this sealed media plan.</label></div>
                <button class="btn btn-danger" type="submit" name="orchestrator_action" value="approve_media_import">Approve and install missing audio</button>
              <?php endif; ?>
            </div>
          <?php endif; ?>
          <?php if (is_array($mediaWorkflow) && !empty($mediaWorkflow['media_execution'])): $execution=$mediaWorkflow['media_execution']; ?>
            <div class="alert <?= ($execution['status']??'')==='completed'?'alert-success':'alert-warning' ?>" role="status">
              <h4>Audio installation: <?= $escape(str_replace('_',' ',$execution['status']??'unknown')) ?></h4>
              <p><?= (int)($execution['completed_count']??0) ?> verified/matching; <?= (int)($execution['failed_count']??0) ?> failed. Database modified: no. FreePBX reloaded: no.</p>
              <ul><?php foreach (($execution['files']??[]) as $file): ?><li><code><?= $escape($file['path']??'') ?></code>: <?= $escape($file['status']??'unknown') ?><?php if (isset($file['sha256'])): ?> &mdash; SHA-256 <code><?= $escape($file['sha256']) ?></code>, <?= (int)($file['size_bytes']??0) ?> bytes<?php endif; ?></li><?php endforeach; ?></ul>
            </div>
          <?php endif; ?>
          <?php if (is_array($mediaWorkflow) && ($mediaWorkflow['stage']??null)==='registration_review'
              && is_array($mediaWorkflow['registration_plan']??null)): $registrationPlan=$mediaWorkflow['registration_plan']; ?>
            <div class="orchestrator-media-import-plan">
              <h4>System Recordings registration plan &mdash; separate approval required</h4>
              <p>This fresh plan was generated after audio installation. It uses only native <code>Recordings::addRecording()</code> with the current web process permissions; no direct SQL, privilege escalation, automatic reload or dependent-configuration changes are used.</p>
              <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Recording</th><th>Classification</th><th>Review reason</th></tr></thead><tbody>
              <?php foreach ($registrationPlan['files'] as $file): ?><tr><td><?= $escape($file['displayname']) ?></td><td><?= $escape(str_replace('_',' ',$file['classification'])) ?></td><td><?= $escape($file['reason']??'') ?></td></tr><?php endforeach; ?>
              </tbody></table></div>
              <p>Plan SHA-256: <code><?= $escape($registrationPlan['plan_sha256']) ?></code>. Blocked: <?= count($registrationPlan['blocked_files']) ?>.</p>
              <input type="hidden" name="approved_registration_plan" value="<?= $escape($registrationPlan['plan_sha256']) ?>">
              <div class="checkbox"><label><input type="checkbox" name="confirm_recording_registration" value="yes" required> I separately approve creating only eligible System Recordings in this sealed plan.</label></div>
              <button class="btn btn-danger" type="submit" name="orchestrator_action" value="approve_recording_registration">Approve System Recordings creation</button>
            </div>
          <?php endif; ?>
          <?php if (is_array($mediaWorkflow) && !empty($mediaWorkflow['registration_result'])): $registered=$mediaWorkflow['registration_result']; ?>
            <div class="alert <?= ($registered['status']??'')==='completed'?'alert-success':'alert-warning' ?>" role="status">
              <h4>Registration: <?= $escape(str_replace('_',' ',$registered['status']??'unknown')) ?></h4>
              <p>Created: <?= count($registered['created']??[]) ?>; already matching: <?= count($registered['already_matching']??[]) ?>; blocked: <?= count($registered['blocked']??[]) ?>; failed: <?= count($registered['failures']??[]) ?>. Apply Config pending: <?= !empty($registered['apply_config_pending'])?'yes':'no' ?>. Reload triggered: no.</p>
              <?php if (!empty($registered['recording_ids'])): ?><ul><?php foreach ($registered['recording_ids'] as $displayname=>$id): ?><li><?= $escape((string)$displayname) ?> &rarr; target ID <?= (int)$id ?></li><?php endforeach; ?></ul><?php endif; ?>
            </div>
            <?php $recordingIdMapResult=$mediaWorkflow['id_mapping']??null; if (is_array($recordingIdMapResult)): ?>
              <h4>Source-to-target recording ID mappings: <?= $escape($recordingIdMapResult['status']??'unknown') ?></h4>
              <?php if (!$recordingIdMapResult['mappings'] && !empty($recordingIdMapResult['unresolved'][0]['reason']) && $recordingIdMapResult['unresolved'][0]['reason']==='source_archive_has_no_recording_id_map'): ?><p class="help-block">This legacy archive contains no portable source recording ID map.</p><?php endif; ?>
              <ul><?php foreach (($recordingIdMapResult['mappings']??[]) as $mappingEntry): ?><li>Source ID <?= (int)$mappingEntry['source_id'] ?> &rarr; target ID <?= (int)$mappingEntry['target_id'] ?> (<?= $escape($mappingEntry['displayname']) ?>)</li><?php endforeach; ?></ul>
              <?php if (!empty($recordingIdMapResult['unresolved'])): ?><h5>Unresolved dependencies</h5><ul><?php foreach ($recordingIdMapResult['unresolved'] as $item): ?><li><?= $escape($item['displayname']??('Source ID '.($item['source_id']??''))) ?>: <?= $escape($item['reason']??'unresolved') ?></li><?php endforeach; ?></ul><?php endif; ?>
              <?php if (!empty($recordingIdMapResult['conflicts'])): ?><h5>Mapping conflicts</h5><ul><?php foreach ($recordingIdMapResult['conflicts'] as $item): ?><li><?= $escape($item['displayname']??('Source ID '.($item['source_id']??''))) ?>: <?= $escape($item['reason']??'conflict') ?></li><?php endforeach; ?></ul><?php endif; ?>
              <p>Dependent configuration was not modified.</p>
            <?php endif; ?>
          <?php endif; ?>
          <?php if (is_array($mediaWorkflow)): ?>
            <button class="btn btn-default" type="submit" name="orchestrator_action" value="discard_media_archive">Discard staged archive and workflow</button>
          <?php endif; ?>
        </div>
      </section>
      <section class="panel panel-default orchestrator-stage" aria-labelledby="stage-reconcile">
        <div class="panel-heading"><span class="orchestrator-step">3</span><h2 id="stage-reconcile">Reconcile</h2><p>Prepare a review-only plan. Orchestrator does not apply changes.</p></div>
        <div class="panel-body">
          <details class="orchestrator-advanced"><summary>Optional explicit trunk role mapping</summary>
            <p>Map only deliberate site-specific equivalents. No implicit exclusions or renumbering.</p>
            <label for="orchestrator-trunk-mapping">Trunk role mapping JSON</label>
            <textarea class="form-control" name="trunk_mapping" id="orchestrator-trunk-mapping" rows="3" placeholder='{&quot;trunk_roles&quot;:[{&quot;reference&quot;:&quot;Example Primary&quot;,&quot;target&quot;:&quot;Example Peer Primary&quot;}]}'><?= $escape($mapping) ?></textarea>
          </details>
          <button class="btn btn-primary" type="submit" name="orchestrator_action" value="reconcile">Prepare reconciliation plan</button>
          <p class="help-block">Creates typed candidates and a target-bound, read-only pre-flight command. No write operation is enabled.</p>
        </div>
      </section>
      <section class="panel panel-default orchestrator-stage" aria-labelledby="stage-verify">
        <div class="panel-heading"><span class="orchestrator-step">4</span><h2 id="stage-verify">Verify</h2><p>Check that the target is unchanged, then verify the proposed outcome.</p></div>
        <div class="panel-body"><div class="row">
          <div class="col-md-6 orchestrator-verify-card"><h3>Target pre-flight</h3>
            <p>Retain the original target capture. Run the plan's read-only pre-flight and paste its fresh output. A changed target invalidates the plan.</p>
            <label for="orchestrator-preflight-input">Fresh target capture JSON</label>
            <textarea class="form-control orchestrator-drop" name="preflightInput" id="orchestrator-preflight-input" rows="5"><?= $escape($preflightInput) ?></textarea>
            <button class="btn btn-default" type="submit" name="orchestrator_action" value="verify_preflight">Verify unchanged target</button>
          </div>
          <div class="col-md-6 orchestrator-verify-card"><h3>Planned outcome</h3>
            <p>After separately reviewed changes, load the saved plan and fresh target capture. Target-only resources must remain preserved.</p>
            <label for="orchestrator-plan-input">Saved plan JSON</label>
            <textarea id="orchestrator-plan-input" name="planInput" class="form-control orchestrator-drop" rows="5" placeholder="Paste or drop the saved typed plan"><?= $escape($planInput) ?></textarea>
            <input type="file" accept=".json,application/json" data-target="orchestrator-plan-input" aria-label="Choose saved plan">
            <button class="btn btn-default" type="submit" name="orchestrator_action" value="verify_outcome">Verify planned configuration</button>
          </div>
        </div></div>
      </section>
    </form>
    <?php if ($notice!==''): ?><div class="alert alert-success" role="status"><?= $escape($notice) ?></div><?php endif; ?>
    <?php if ($error!==''): ?><div class="alert alert-danger" role="alert"><?= $escape($error) ?></div><?php endif; ?>
    <?php if (is_array($mediaResult)): ?>
      <section class="panel panel-info orchestrator-result" id="orchestrator-media-results"><div class="panel-heading"><h2>Media dependency comparison</h2></div><div class="panel-body">
        <p class="alert alert-info">Validated media comparison. No audio files were transferred, imported, or changed.</p>
        <?php foreach ($mediaResult['recordings'] as $recording): ?>
          <h3><?= $escape($recording['displayname']) ?> <span class="label orchestrator-media-label orchestrator-media-<?= $escape($recording['status']) ?>"><?= $escape(str_replace('_',' ',$recording['status'])) ?></span></h3>
          <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Reference</th><th>Format</th><th>Result</th><th>Source</th><th>Target</th></tr></thead><tbody>
          <?php foreach ($recording['variants'] as $variant): ?>
            <tr><td><?= $escape($variant['reference']) ?></td><td><?= $escape($variant['format']) ?></td>
              <td><span class="label orchestrator-media-label orchestrator-media-<?= $escape($variant['status']) ?>"><?= $escape(str_replace('_',' ',$variant['status'])) ?></span></td>
              <td><?= $escape((string)($variant['source_status']??'available')) ?></td><td><?= $escape((string)($variant['target_status']??'available')) ?></td></tr>
          <?php endforeach; ?></tbody></table></div>
        <?php endforeach; ?>
        <?php if ($mediaResult['additional_target_recordings']): ?><h3>Additional target media</h3>
          <?php foreach ($mediaResult['additional_target_recordings'] as $extra): ?><p><strong><?= $escape($extra['displayname']) ?></strong> &mdash; target-only; no deletion proposed.</p>
            <ul><?php foreach ($extra['references'] as $extraReference): ?><li><?= $escape($extraReference['reference']) ?> (<?= $escape($extraReference['format']) ?>):
              <span class="label orchestrator-media-label orchestrator-media-<?= $escape($extraReference['status']) ?>"><?= $escape(str_replace('_',' ',$extraReference['status'])) ?></span></li><?php endforeach; ?></ul>
          <?php endforeach; ?>
        <?php else: ?><p>No additional target recordings.</p><?php endif; ?>
      </div></section>
    <?php endif; ?>
    <?php if (is_array($result)): ?>
      <section class="panel panel-info orchestrator-result" id="orchestrator-sections"><div class="panel-heading"><h2>Result</h2></div><div class="panel-body">
      <p class="alert alert-info"><?= $escape(str_replace('_',' ',(string)($result['status']??'complete'))) ?></p>
      <?php if (isset($result['preflight'])): ?>
        <p>Review candidate operations. Target-only items will not be deleted. Corrective execution is disabled. Run this target-bound read-only pre-flight before considering any independently reviewed change.</p>
        <p><?= count($result['candidates']) ?> candidate operations; <?= count($result['preserve']) ?> target-only items preserved.</p>
        <?php
          $eligibleExtensions=[];
          if (($result['status']??null)==='review_only' && !isset($result['deferred_operations'])) {
            foreach ($result['candidates'] as $extensionCandidate) {
              if (($extensionCandidate['resource']??null)!=='extensions'
                  || ($extensionCandidate['operation']??null)!=='create_candidate'
                  || !isset($extensionCandidate['provisioning_draft'])
                  || ($extensionCandidate['provisioning_draft']['kind']??null)!=='create_pjsip_extension') { continue; }
              foreach ($result['candidates'] as $deviceCandidate) {
                if (($deviceCandidate['resource']??null)==='devices'
                    && ($deviceCandidate['operation']??null)==='create_candidate'
                    && ($deviceCandidate['depends_on']??null)===[$extensionCandidate['id']]
                    && ($deviceCandidate['desired'][0]??null)===($extensionCandidate['desired'][0]??null)
                    && ($deviceCandidate['desired'][2]??null)===($extensionCandidate['desired'][0]??null)) {
                  $eligibleExtensions[(string)$extensionCandidate['desired'][0]]=$extensionCandidate['desired'][1]??'';
                  break;
                }
              }
            }
          }
        ?>
        <?php if ($eligibleExtensions): ?>
          <form method="post" action="" class="orchestrator-isolate-form">
            <input type="hidden" name="orchestrator_token" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="collector_profile" value="<?= $escape($profile) ?>">
            <input type="hidden" name="reference" value="<?= $escape($reference) ?>">
            <input type="hidden" name="target" value="<?= $escape($target) ?>">
            <input type="hidden" name="preflightInput" value="<?= $escape($preflightInput) ?>">
            <input type="hidden" name="planInput" value="<?= $escape($planInput) ?>">
            <input type="hidden" name="trunk_mapping" value="<?= $escape($mapping) ?>">
            <label for="orchestrator-extension-selection">Select an eligible missing PJSIP extension for pair isolation</label>
            <select class="form-control" id="orchestrator-extension-selection" name="extensionSelection" required>
              <option value="">Choose an extension</option>
              <?php foreach ($eligibleExtensions as $number=>$name): ?>
                <option value="<?= $escape($number) ?>" <?= $extensionSelection===$number?'selected':'' ?>><?= $escape($number.' — '.$name) ?></option>
              <?php endforeach; ?>
            </select>
            <button class="btn btn-default" type="submit" name="orchestrator_action" value="isolate_extension">Isolate pair for review</button>
            <p class="help-block">The server rebuilds the plan and revalidates this selection. The full plan remains available by preparing reconciliation again.</p>
          </form>
        <?php endif; ?>
      <?php endif; ?>
      <?php if (isset($result['preflight']) && !isset($result['deferred_operations'])): ?>
        <textarea id="orchestrator-plan-export" hidden readonly><?= $escape(ConfigurationCapture::encode($result)) ?></textarea>
        <button class="btn btn-default" type="button" data-download-command="orchestrator-plan-export" data-filename="orchestrator-reconciliation-plan.json">Download typed plan</button>
        <details class="orchestrator-advanced"><summary>Inspect typed plan and checksums</summary>
          <p><small>Plan SHA-256: <code><?= $escape($result['plan_sha256']) ?></code></small></p>
          <p>Pre-flight command</p><textarea class="form-control" id="orchestrator-guarded-command" readonly rows="6"><?= $escape($result['preflight']['command']) ?></textarea>
          <button class="btn btn-default" type="button" data-copy="orchestrator-guarded-command">Copy pre-flight command</button>
          <button class="btn btn-default" type="button" data-download-command="orchestrator-guarded-command" data-filename="orchestrator-preflight.sh">Download pre-flight</button>
          <p class="help-block">Command SHA-256: <code><?= $escape($result['preflight']['sha256']) ?></code></p>
        </details>
      <?php endif; ?>
      <?php if (isset($result['deferred_operations'])): ?>
        <p>Isolated extension <strong><?= $escape((string)($result['candidates'][0]['desired'][0]??'')) ?></strong> with its dependent device. <?= count($result['deferred_operations']) ?> other operations are deferred; target guards are retained and writes remain disabled.</p>
        <textarea id="orchestrator-plan-export" hidden readonly><?= $escape(ConfigurationCapture::encode($result)) ?></textarea>
        <button class="btn btn-default" type="button" data-download-command="orchestrator-plan-export" data-filename="orchestrator-isolated-extension-plan.json">Download isolated plan</button>
        <p class="help-block">For a fresh local target check, use <code>fwconsole orchestrator preflight-create orchestrator-isolated-extension-plan.json</code>. This command only checks the plan; it does not apply changes.</p>
        <details class="orchestrator-advanced"><summary>Inspect isolated plan and deferred operations</summary>
          <p><small>Plan SHA-256: <code><?= $escape($result['plan_sha256']) ?></code></small></p>
          <p><?= count($result['candidates']) ?> selected operations; <?= count($result['deferred_operations']) ?> deferred operations.</p>
          <pre class="orchestrator-evidence"><?= $escape(json_encode($result['deferred_operations'],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)) ?></pre>
        </details>
      <?php endif; ?>
      <?php if (isset($result['sections'])): ?>
        <div class="table-responsive"><table class="table table-striped">
          <thead><tr><th>Section</th><th>Reference</th><th>Target</th><th>Result</th><th>Missing</th><th>Unexpected</th></tr></thead>
          <tbody><?php foreach ($result['sections'] as $name=>$section): ?>
            <tr><td><?= $escape(str_replace('_',' ',$name)) ?></td><td><?= (int)$section['expected_count'] ?></td><td><?= (int)$section['actual_count'] ?></td>
            <td><?= $section['matches']?'Match':'Review required' ?></td><td><?= count($section['missing']) ?></td><td><?= count($section['unexpected']) ?></td></tr>
          <?php endforeach; ?></tbody>
        </table></div>
      <?php endif; ?>
      <details class="orchestrator-advanced"><summary>Inspect raw evidence and action candidates</summary><pre class="orchestrator-evidence"><?= $escape(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)) ?></pre></details>
      </div></section>
    <?php endif; ?>
    <?php if ($export!=='' && !$captureReady): ?>
      <textarea id="orchestrator-export" hidden readonly><?= $escape($export) ?></textarea>
      <button type="button" class="btn btn-primary" id="orchestrator-download">Download validated capture (.json)</button>
    <?php endif; ?>
</div>
<script src="modules/orchestrator/assets/js/workbench.js"></script>
