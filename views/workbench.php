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
require_once dirname(__DIR__).'/Engine/OrchestrationEngine.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaCaptureWorkflow.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaManifest.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaComparison.php';
$escape=static function(string $value):string { return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); };
$reference=''; $target=''; $preflightInput=''; $planInput=''; $mapping=''; $extensionSelection='';
$result=null; $error=''; $export=''; $notice=''; $profile='all'; $captureReady=false;
$mediaReference=''; $mediaTarget=''; $mediaTargetExport=''; $mediaTargetReady=false; $mediaResult=null;
if (session_status()!==PHP_SESSION_ACTIVE) { http_response_code(403); exit('Authenticated administration session required.'); }
if (!isset($_SESSION['orchestrator_csrf'])) { $_SESSION['orchestrator_csrf']=bin2hex(random_bytes(32)); }
$csrf=$_SESSION['orchestrator_csrf'];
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
        foreach (['reference','target','preflightInput','planInput','extensionSelection','mediaReference','mediaTarget'] as $field) {
            $value=$_POST[$field]??'';
            if (!is_string($value) || strlen($value)>CommandCompiler::MAX_BYTES) { throw new InvalidArgumentException('Configuration capture exceeds 2 MB.'); }
            ${$field}=$value;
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
              $freepbx=isset($GLOBALS['freepbx']) && is_object($GLOBALS['freepbx']) && isset($GLOBALS['freepbx']->Config)
                ?$GLOBALS['freepbx']->Config:null;
              if (!is_object($freepbx) || !method_exists($freepbx,'get')) { throw new RuntimeException('Local media configuration is unavailable.'); }
              $astVarLibDir=$freepbx->get('ASTVARLIBDIR');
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
      $error=$e->getMessage();
      if (in_array($_POST['orchestrator_action']??'', ['capture_media_target','compare_media'],true)
          && (strpos($error,'/')!==false || strpos($error,'\\')!==false)) {
        $error='Media capture or comparison failed validation. Check the selected manifests and local media configuration.';
      }
    }
}
$referenceLoaded=false; $targetLoaded=false;
foreach (['reference'=>$reference,'target'=>$target] as $role=>$value) {
  if (trim($value)==='') { continue; }
  try { $engine->import($value); ${$role.'Loaded'}=true; }
  catch (Throwable $ignored) { ${$role.'Loaded'}=false; }
}
$manifest=$engine->collectManifest($profile);
?>
<link rel="stylesheet" href="modules/orchestrator/assets/css/workbench.css">
<div class="container-fluid" id="orchestrator-workbench">
  <div class="orchestrator-header">
    <h1>Orchestrator <small>0.1.29 &middot; Development build</small></h1>
    <p class="lead">Capture, compare and safely plan PBX configuration changes.</p>
    <div class="alert alert-warning" role="status">Development only. No corrective writes or automatic Apply Config. Review every proposed action.</div>
  </div>
    <form method="post" action="" id="orchestrator-form" autocomplete="off">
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
          <?php foreach (['reference'=>$reference,'target'=>$target] as $role=>$value): ?>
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
                      <textarea id="orchestrator-reference" name="reference" class="form-control orchestrator-drop" rows="8" spellcheck="false" placeholder="Paste reference JSON or drop a capture file"><?= $escape($value) ?></textarea>
                      <button class="btn btn-default" type="submit" name="orchestrator_action" value="validate_reference">Validate reference</button>
                      <button class="btn btn-default" type="submit" name="orchestrator_action" value="export_reference">Export selected profile</button>
                    </details>
                  </div>
                <?php else: ?>
                  <label for="orchestrator-target">Target capture JSON</label>
                  <textarea id="orchestrator-target" name="target" class="form-control orchestrator-drop" rows="8" spellcheck="false" placeholder="Paste JSON here or drop a capture file"><?= $escape($value) ?></textarea>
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
