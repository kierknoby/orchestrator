<?php
declare(strict_types=1);
namespace FreePBX\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
require_once dirname(__DIR__).'/Engine/OrchestrationEngine.php';

class Orchestrator extends Command
{
    protected function configure(): void
    {
        $this->setName('orchestrator')->setDescription('Engineer-led PBX configuration inspection and reconciliation')
            ->addArgument('action',InputArgument::REQUIRED,'capture | collect | manifest | import | export | validate | compare | reconcile | verify | verify-preflight | verify-outcome')
            ->addArgument('reference',InputArgument::OPTIONAL,'Configuration capture file for import, or - for stdin')
            ->addArgument('target',InputArgument::OPTIONAL,'Target configuration capture file')
            ->addOption('profile',null,InputOption::VALUE_REQUIRED,'identity, extensions, routing or all','all')
            ->addOption('mapping',null,InputOption::VALUE_REQUIRED,'Optional local JSON trunk role mapping file');
    }

    protected function execute(InputInterface $input,OutputInterface $output): int
    {
        $engine=new \FreePBX\modules\Orchestrator\Engine\OrchestrationEngine();
        try {
            $action=$input->getArgument('action');
            $profile=(string)$input->getOption('profile');
            if ($action==='capture') {
                $output->writeln($engine->capture($profile),OutputInterface::OUTPUT_RAW);
                return 0;
            }
            if ($action==='collect') {
                $output->write($engine->collectCommand($profile),false,OutputInterface::OUTPUT_RAW);
                return 0;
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
                    case 'plan': $result=$engine->plan($ref,$this->readCapture($input->getArgument('target')),$mapping); break;
                    case 'verify-preflight': $result=$engine->verifyPreflight($ref,$this->readCapture($input->getArgument('target'))); break;
                    case 'verify-outcome': $result=$engine->verifyOutcome($ref,$this->readCapture($input->getArgument('target'))); break;
                    default: throw new \InvalidArgumentException('Unknown operation.');
                }
            }
            $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
            return in_array($result['status']??'',['review_required','incomplete_scope','blocked_review_required','review_only','preflight_changed','configuration_matches_pending_apply'],true)?2:0;
        } catch (\Throwable $e) {
            $output->writeln('Orchestrator: '.$e->getMessage(),OutputInterface::OUTPUT_RAW);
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
}
