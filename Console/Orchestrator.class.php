<?php
declare(strict_types=1);
namespace FreePBX\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
require_once dirname(__DIR__).'/Engine/OrchestrationEngine.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaCaptureWorkflow.php';

class Orchestrator extends Command
{
    protected function configure(): void
    {
        $this->setName('orchestrator')->setDescription('Engineer-led PBX configuration inspection and reconciliation')
            ->addArgument('action',InputArgument::REQUIRED,'capture | capture-media | collect | manifest | import | export | validate | compare | reconcile | verify | verify-preflight | verify-outcome | preflight-create')
            ->addArgument('reference',InputArgument::OPTIONAL,'Configuration capture, plan file for preflight-create, or - for stdin')
            ->addArgument('target',InputArgument::OPTIONAL,'Target configuration capture file')
            ->addOption('profile',null,InputOption::VALUE_REQUIRED,'identity, extensions, routing, ringgroups, ivr, queues, announcements, timeconditions, recordings or all','all')
            ->addOption('language',null,InputOption::VALUE_REQUIRED,'Comma-separated language allowlist for capture-media (default: en)')
            ->addOption('format',null,InputOption::VALUE_REQUIRED,'Comma-separated format allowlist for capture-media (default: wav)')
            ->addOption('mapping',null,InputOption::VALUE_REQUIRED,'Optional local JSON trunk role mapping file')
            ->addOption('extension',null,InputOption::VALUE_REQUIRED,'Isolate one missing fixed PJSIP extension and its required device (reconcile only)');
    }

    protected function execute(InputInterface $input,OutputInterface $output): int
    {
        $engine=new \FreePBX\modules\Orchestrator\Engine\OrchestrationEngine();
        $action=null;
        try {
            $action=$input->getArgument('action');
            $profile=(string)$input->getOption('profile');
            $extensionOption=$input->getOption('extension');
            if ($input->getOption('language')!==null && $action!=='capture-media') {
                throw new \InvalidArgumentException('--language is supported only with capture-media.');
            }
            if ($input->getOption('format')!==null && $action!=='capture-media') {
                throw new \InvalidArgumentException('--format is supported only with capture-media.');
            }
            if ($extensionOption!==null && $action!=='reconcile') {
                throw new \InvalidArgumentException('--extension is supported only with reconcile.');
            }
            if ($action==='capture') {
                $output->writeln($engine->capture($profile),OutputInterface::OUTPUT_RAW);
                return 0;
            }
            if ($action==='capture-media') {
                if ($profile!=='all' && $profile!=='recordings') { throw new \InvalidArgumentException('capture-media always uses the recordings profile.'); }
                $languages=$this->selectionList((string)($input->getOption('language')??'en'),'language');
                $formats=$this->selectionList((string)($input->getOption('format')??'wav'),'format');
                $capture=$engine->capture('recordings');
                $freepbx=$GLOBALS['freepbx']??null;
                $config=is_object($freepbx) && isset($freepbx->Config)?$freepbx->Config:null;
                if (!is_object($config) || !method_exists($config,'get')) {
                    throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.');
                }
                $astVarLibDir=$config->get('ASTVARLIBDIR');
                if (!is_string($astVarLibDir) || $astVarLibDir==='' || strpos($astVarLibDir,"\0")!==false) {
                    throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.');
                }
                $soundsDirectory=rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds';
                $result=(new \FreePBX\modules\Orchestrator\Engine\RecordingMediaCaptureWorkflow())
                    ->build($capture,$soundsDirectory,$languages,$formats);
                $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
                return 0;
            }
            if ($action==='collect') {
                $output->write($engine->collectCommand($profile),false,OutputInterface::OUTPUT_RAW);
                return 0;
            }
            if ($action==='preflight-create') {
                try {
                    $plan=json_decode($this->readPlanFile($input->getArgument('reference')),true,32,JSON_THROW_ON_ERROR);
                    if (!is_array($plan)) { throw new \InvalidArgumentException('Malformed plan.'); }
                    $freshTarget=$engine->import($engine->capture('all'));
                    $result=\FreePBX\modules\Orchestrator\Engine\NativeExtensionAdapter::preflight($plan,$freshTarget);
                } catch (\Throwable $error) {
                    $result=['status'=>'rejected_preflight','execution_enabled'=>false,
                        'reason'=>'Plan could not be validated or a fresh local capture was unavailable.'];
                }
                $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
                return ($result['status']??null)==='approval_ready'?0:1;
            }
            $mappingPath=$input->getOption('mapping');
            $mapping=$mappingPath===null?'':$this->readCapture($mappingPath);
            if ($action==='manifest') { $result=$engine->collectManifest($profile); }
            else {
                $ref=$this->readCapture($input->getArgument('reference'));
                switch ($action) {
                    case 'import': $result=$engine->import($ref); break;
                    case 'export': $result=$engine->exportSubset($ref,$profile); break;
                    case 'validate': $result=$engine->validate($ref); break;
                    case 'compare':
                    case 'verify': $result=$engine->compare($ref,$this->readCapture($input->getArgument('target')),$mapping); break;
                    case 'reconcile':
                    case 'plan':
                        $targetInput=$this->readCapture($input->getArgument('target'));
                        $result=$engine->plan($ref,$targetInput,$mapping);
                        if ($extensionOption!==null && $action==='reconcile') {
                            $targetCapture=$engine->import($targetInput);
                            $result=\FreePBX\modules\Orchestrator\Engine\NativeExtensionAdapter::isolateCreatePlan($result,$targetCapture,(string)$extensionOption);
                        }
                        break;
                    case 'verify-preflight': $result=$engine->verifyPreflight($ref,$this->readCapture($input->getArgument('target'))); break;
                    case 'verify-outcome': $result=$engine->verifyOutcome($ref,$this->readCapture($input->getArgument('target'))); break;
                    default: throw new \InvalidArgumentException('Unknown operation.');
                }
            }
            $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
            return in_array($result['status']??'',['review_required','incomplete_scope','blocked_review_required','review_only','preflight_changed','configuration_matches_pending_apply'],true)?2:0;
        } catch (\Throwable $e) {
            $message=$e->getMessage();
            if ($action==='capture-media' && (strpos($message,'/')!==false || strpos($message,'\\')!==false)) {
                $message='Media capture failed validation or local verification.';
            }
            $output->writeln('Orchestrator: '.$message,OutputInterface::OUTPUT_RAW);
            return 1;
        }
    }
    private function readCapture(?string $file): string
    {
        if ($file===null || ($file!=='-' && !is_file($file))) { throw new \InvalidArgumentException('A local configuration capture file is required.'); }
        $handle=fopen($file==='-'?'php://stdin':$file,'rb');
        if ($handle===false) { throw new \RuntimeException('Cannot open configuration capture.'); }
        try {
            $data=stream_get_contents($handle,2097153);
            if ($data===false || strlen($data)>2097152) { throw new \InvalidArgumentException('Configuration capture is too large.'); }
            return $data;
        } finally { fclose($handle); }
    }

    private function readPlanFile(?string $file): string
    {
        if ($file===null || $file==='-' || !is_file($file) || is_link($file)) {
            throw new \InvalidArgumentException('A regular local plan file is required.');
        }
        $handle=fopen($file,'rb');
        if ($handle===false) { throw new \RuntimeException('Cannot open plan file.'); }
        try {
            $data=stream_get_contents($handle,2097153);
            if ($data===false || $data==='' || strlen($data)>2097152) {
                throw new \InvalidArgumentException('Plan file is empty or exceeds 2 MB.');
            }
            return $data;
        } finally { fclose($handle); }
    }

    private function selectionList(string $input,string $kind): array
    {
        $values=explode(',',$input);
        $maximum=$kind==='language'?20:5;
        if ($input==='' || count($values)>$maximum) { throw new \InvalidArgumentException('Invalid bounded '.$kind.' selection.'); }
        foreach ($values as $value) {
            if ($value==='' || trim($value)!==$value) { throw new \InvalidArgumentException('Invalid bounded '.$kind.' selection.'); }
        }
        return $values;
    }
}
