<?php
if (!defined('FREEPBX_IS_AUTH') || !isset($engine)) {
    http_response_code(403);
    exit('No direct access allowed');
}
use FreePBX\modules\Orchestrator\Engine\CommandCompiler;
use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
$escape=static function(string $value):string { return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); };
$reference=''; $target=''; $preflightInput=''; $planInput=''; $mapping='';
$result=null; $error=''; $export=''; $profile='all';
if (session_status()!==PHP_SESSION_ACTIVE) { http_response_code(403); exit('Authenticated administration session required.'); }
if (!isset($_SESSION['orchestrator_csrf'])) { $_SESSION['orchestrator_csrf']=bin2hex(random_bytes(32)); }
$csrf=$_SESSION['orchestrator_csrf'];
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST' && isset($_POST['orchestrator_action'])) {
    try {
        if (!is_string($_POST['orchestrator_token']??null) || !hash_equals($csrf,$_POST['orchestrator_token'])) { throw new InvalidArgumentException('Invalid request token.'); }
        $chosen=$_POST['collector_profile']??'all';
        if (!is_string($chosen) || !isset($engine->profiles()[$chosen])) { throw new InvalidArgumentException('Unknown inspection profile.'); }
        $profile=$chosen;
        foreach (['reference','target','preflightInput','planInput'] as $field) {
            $value=$_POST[$field]??'';
            if (!is_string($value) || strlen($value)>CommandCompiler::MAX_BYTES) { throw new InvalidArgumentException('Configuration capture exceeds 2 MB.'); }
            ${$field}=$value;
        }
        $mapping=$_POST['trunk_mapping']??'';
        if (!is_string($mapping) || strlen($mapping)>65536) { $mapping=''; throw new InvalidArgumentException('Role mapping exceeds 64 KB.'); }
        switch ($_POST['orchestrator_action']) {
            case 'generate': break;
            case 'validate_reference': $result=$engine->validate($reference); $export=ConfigurationCapture::encode($engine->import($reference)); break;
            case 'validate_target': $result=$engine->validate($target); $export=ConfigurationCapture::encode($engine->import($target)); break;
            case 'export_reference': $export=ConfigurationCapture::encode($engine->exportSubset($reference,$profile)); break;
            case 'export_target': $export=ConfigurationCapture::encode($engine->exportSubset($target,$profile)); break;
            case 'compare':
            case 'verify': $result=$engine->compare($reference,$target,$mapping); break;
            case 'reconcile': $result=$engine->plan($reference,$target,$mapping); break;
            case 'verify_preflight': $result=$engine->verifyPreflight($target,$preflightInput); break;
            case 'verify_outcome': $result=$engine->verifyOutcome($planInput,$preflightInput); break;
            default: throw new InvalidArgumentException('Unrecognised action.');
        }
    } catch (Throwable $e) { $error=$e->getMessage(); }
}
$manifest=$engine->collectManifest($profile);
?>
<div class="container-fluid" id="orchestrator-workbench">
  <div class="display no-border">
    <h1>Orchestrator <small>0.1.0 &middot; Development build</small></h1>
    <p>Inspect, reconcile and verify a desired PBX configuration.</p>
    <div class="alert alert-warning">Development only. FreePBX 16 and 17 development test targets; integration is not yet verified. No writes or automatic Apply Config.</div>
    <form method="post" action="" id="orchestrator-form" autocomplete="off">
      <input type="hidden" name="orchestrator_token" value="<?= $escape($csrf) ?>">
      <h2>1. Inspect configuration</h2>
      <label for="orchestrator-profile">Inspection / export profile</label>
      <select class="form-control" name="collector_profile" id="orchestrator-profile">
      <?php foreach (['identity'=>'Identity and pending changes','extensions'=>'Extensions and devices','routing'=>'Routing and devices','all'=>'All supported sections'] as $name=>$label): ?>
        <option value="<?= $escape($name) ?>" <?= $profile===$name?'selected':'' ?>><?= $escape($label) ?></option>
      <?php endforeach; ?>
      </select>
      <button class="btn btn-default" type="submit" name="orchestrator_action" value="generate">Generate inspection command</button>
      <p>Review the read-only command, then run it on an isolated PBX. The wrapper verifies the pasted PHP payload and lints it before running it. Keep resulting configuration data private. Copy only the JSON output.</p>
      <label for="orchestrator-command">Inspection command</label>
      <textarea class="form-control" rows="7" id="orchestrator-command" readonly spellcheck="false"><?= $escape($manifest['command']) ?></textarea>
      <button class="btn btn-default" type="button" id="orchestrator-copy" data-copy="orchestrator-command">Copy command</button>
      <button class="btn btn-default" type="button" data-download-command="orchestrator-command" data-filename="orchestrator-inspection.sh">Download command</button>
      <span id="orchestrator-copy-status" aria-live="polite"></span>
      <p><small>Command SHA-256: <code><?= $escape($manifest['sha256']) ?></code> &middot; <?= (int)$manifest['bytes'] ?> bytes<br>Payload SHA-256: <code><?= $escape($manifest['payload_sha256']) ?></code></small></p>
      <hr>
      <h2>2. Import reference and target</h2>
      <p>Paste JSON or drop a small configuration capture file into either field. Validate before exporting. Target-only configuration is preserved by default.</p>
      <div class="row">
      <?php foreach (['reference'=>$reference,'target'=>$target] as $role=>$value): ?>
        <div class="col-md-6"><div class="panel panel-default">
          <div class="panel-heading"><strong><?= ucfirst($role) ?> PBX</strong></div><div class="panel-body">
            <label for="orchestrator-<?= $role ?>"><?= ucfirst($role) ?> JSON</label>
            <textarea id="orchestrator-<?= $role ?>" name="<?= $role ?>" class="form-control orchestrator-drop" rows="9" spellcheck="false" placeholder="Paste JSON or drop a configuration capture here"><?= $escape($value) ?></textarea>
            <label for="orchestrator-<?= $role ?>-file">Or choose a JSON configuration capture</label>
            <input type="file" accept=".json,application/json" id="orchestrator-<?= $role ?>-file" data-target="orchestrator-<?= $role ?>">
            <p class="help-block">Maximum 2 MB.</p>
            <button class="btn btn-default" type="submit" name="orchestrator_action" value="validate_<?= $role ?>">Validate <?= $role ?></button>
            <button class="btn btn-default" type="submit" name="orchestrator_action" value="export_<?= $role ?>">Export selected profile</button>
          </div></div></div>
      <?php endforeach; ?>
      </div>
      <p id="orchestrator-file-status" aria-live="polite"></p>
      <h2>3. Reconcile</h2>
      <details><summary>Optional explicit trunk roles</summary>
      <p>Only map deliberate site-specific equivalents. No implicit exclusions or renumbering.</p>
      <label for="orchestrator-trunk-mapping">Trunk role mapping JSON</label>
      <textarea class="form-control" name="trunk_mapping" id="orchestrator-trunk-mapping" rows="3" placeholder='{&quot;trunk_roles&quot;:[{&quot;reference&quot;:&quot;Example Primary&quot;,&quot;target&quot;:&quot;Example Peer Primary&quot;}]}'><?= $escape($mapping) ?></textarea></details>
      <button class="btn btn-default" type="submit" name="orchestrator_action" value="compare">Compare PBXs</button>
      <button class="btn btn-primary" type="submit" name="orchestrator_action" value="reconcile">Prepare reconciliation plan</button>
      <button class="btn btn-default" type="submit" name="orchestrator_action" value="verify">Compare after approved changes</button>
      <h2>4. Verify target pre-flight</h2>
      <p>Retain the original target capture. Run the generated pre-flight command, then paste the returned capture below. A changed configuration invalidates the plan.</p>
      <label for="orchestrator-preflight-input">Fresh target JSON</label>
      <textarea class="form-control orchestrator-drop" name="preflightInput" id="orchestrator-preflight-input" rows="4"><?= $escape($preflightInput) ?></textarea>
      <button class="btn btn-default" type="submit" name="orchestrator_action" value="verify_preflight">Verify unchanged target</button>
      <h2>5. Verify desired outcome</h2>
      <p>After separately reviewed changes, load the saved plan and the fresh target capture above. Verify the proposed changes while preserving target-only resources.</p>
      <label for="orchestrator-plan-input">Saved plan JSON</label>
      <textarea id="orchestrator-plan-input" name="planInput" class="form-control orchestrator-drop" rows="4"><?= $escape($planInput) ?></textarea>
      <input type="file" accept=".json,application/json" data-target="orchestrator-plan-input" aria-label="Choose saved plan">
      <button class="btn btn-default" type="submit" name="orchestrator_action" value="verify_outcome">Verify planned configuration</button>
    </form>
    <?php if ($error!==''): ?><div class="alert alert-danger" role="alert"><?= $escape($error) ?></div><?php endif; ?>
    <?php if (is_array($result)): ?>
      <h2>Next action</h2>
      <p class="alert alert-info"><?= $escape(str_replace('_',' ',(string)($result['status']??'complete'))) ?></p>
      <?php if (isset($result['preflight'])): ?>
        <p>Review candidate operations. Target-only items will not be deleted. Corrective execution is disabled. Run this target-bound read-only pre-flight before considering any independently reviewed change.</p>
        <p><?= count($result['candidates']) ?> candidate operations; <?= count($result['preserve']) ?> target-only items preserved.</p>
        <textarea id="orchestrator-plan-export" hidden readonly><?= $escape(ConfigurationCapture::encode($result)) ?></textarea>
        <button class="btn btn-default" type="button" data-download-command="orchestrator-plan-export" data-filename="orchestrator-reconciliation-plan.json">Download typed plan</button>
        <p><small>Plan SHA-256: <code><?= $escape($result['plan_sha256']) ?></code></small></p>
        <textarea class="form-control" id="orchestrator-guarded-command" readonly rows="6"><?= $escape($result['preflight']['command']) ?></textarea>
        <button class="btn btn-default" type="button" data-copy="orchestrator-guarded-command">Copy pre-flight command</button>
        <button class="btn btn-default" type="button" data-download-command="orchestrator-guarded-command" data-filename="orchestrator-preflight.sh">Download pre-flight</button>
        <p><small>SHA-256: <code><?= $escape($result['preflight']['sha256']) ?></code></small></p>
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
      <details><summary>Inspect evidence and action candidates</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere"><?= $escape(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)) ?></pre></details>
    <?php endif; ?>
    <?php if ($export!==''): ?>
      <textarea id="orchestrator-export" hidden readonly><?= $escape($export) ?></textarea>
      <button type="button" class="btn btn-primary" id="orchestrator-download">Download validated capture (.json)</button>
    <?php endif; ?>
  </div>
</div>
<script src="modules/orchestrator/assets/js/workbench.js"></script>
