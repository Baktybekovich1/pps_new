<?php

namespace App\Command;

use App\Entity\Institute;
use App\Entity\Organization;
use App\Entity\Teacher;
use App\Repository\BilimtrackLinkRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Loads the links a human has checked. The file maps Bilimtrack ids to ours:
 * {"organizations": {"18": 1}, "institutes": {"82": 5}, "teachers": {"501": 7}}.
 *
 * Nothing is written unless every line is valid. An existing link is never
 * changed to another one, so the same file may be loaded again.
 */
#[AsCommand(
    name: 'app:bilimtrack:link',
    description: 'Link organizations, institutes and teachers to their Bilimtrack ids from a JSON file.',
)]
class BilimtrackLinkCommand extends Command
{
    /** Section => entity and the field that holds the Bilimtrack id. */
    private const SECTIONS = [
        'organizations' => [Organization::class, 'bilimtrackId'],
        'institutes' => [Institute::class, 'bilimtrackUnitId'],
        'teachers' => [Teacher::class, 'bilimtrackUserId'],
    ];

    public function __construct(
        private readonly EntityManagerInterface          $entityManager,
        private readonly BilimtrackLinkRequestRepository $linkRequestRepository,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'JSON file with the links')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check the file and print the counts, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $file = $input->getArgument('file');
        $links = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($links)) {
            $io->error('The file is missing or is not a JSON object.');

            return Command::FAILURE;
        }

        $errors = [];
        $counts = [];
        $changes = [];
        foreach (array_diff(array_keys($links), array_keys(self::SECTIONS)) as $unknown) {
            $errors[] = sprintf('Unknown section "%s".', $unknown);
        }
        foreach (self::SECTIONS as $section => [$class, $field]) {
            $entries = $links[$section] ?? [];
            if (!is_array($entries)) {
                $errors[] = sprintf('%s: expected an object.', $section);
                continue;
            }
            [$new, $sectionErrors] = $this->check($section, $class, $field, $entries);
            $changes[$section] = $new;
            $counts[] = sprintf('%s: %d new, %d already linked', $section, count($new), count($entries) - count($new));
            array_push($errors, ...$sectionErrors);
        }

        if ([] !== $errors) {
            $io->error($errors);
            $io->text('Nothing was changed.');

            return Command::FAILURE;
        }

        $io->listing($counts);
        if ($input->getOption('dry-run')) {
            $io->note('Dry run, nothing was changed.');

            return Command::SUCCESS;
        }

        $this->entityManager->wrapInTransaction(function () use ($changes, $links) {
            foreach ($changes as $section => $new) {
                [$class, $field] = self::SECTIONS[$section];
                foreach ($new as $bilimtrackId => $entity) {
                    $this->entityManager->getClassMetadata($class)->setFieldValue($entity, $field, $bilimtrackId);
                }
            }
            $this->linkRequestRepository->removeFor(array_keys($links['teachers'] ?? []));
        });
        $io->success('Links are saved.');

        return Command::SUCCESS;
    }

    /**
     * @param class-string $class
     * @param array<mixed> $entries
     *
     * @return array{array<int, object>, string[]} entities to link by Bilimtrack id, and what is wrong
     */
    private function check(string $section, string $class, string $field, array $entries): array
    {
        $repository = $this->entityManager->getRepository($class);
        $metadata = $this->entityManager->getClassMetadata($class);
        $new = [];
        $errors = [];
        $seen = [];

        foreach ($entries as $bilimtrackId => $id) {
            $line = sprintf('%s: %s → %s', $section, $bilimtrackId, json_encode($id));
            if (!is_int($bilimtrackId) || $bilimtrackId < 1 || !is_int($id) || $id < 1) {
                $errors[] = $line.': both ids must be positive integers.';
                continue;
            }
            if (isset($seen[$id])) {
                $errors[] = sprintf('%s: already listed for %d.', $line, $seen[$id]);
                continue;
            }
            $seen[$id] = $bilimtrackId;

            $entity = $repository->find($id);
            if (null === $entity) {
                $errors[] = $line.': not found.';
                continue;
            }
            $current = $metadata->getFieldValue($entity, $field);
            if ($current === $bilimtrackId) {
                continue;
            }
            if (null !== $current) {
                $errors[] = sprintf('%s: already linked to %d.', $line, $current);
                continue;
            }
            if (null !== $repository->findOneBy([$field => $bilimtrackId])) {
                $errors[] = $line.': this Bilimtrack id is already linked to another record.';
                continue;
            }
            $new[$bilimtrackId] = $entity;
        }

        return [$new, $errors];
    }
}
