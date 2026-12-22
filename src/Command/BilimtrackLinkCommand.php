<?php

namespace App\Command;

use App\Entity\Institute;
use App\Entity\Organization;
use App\Entity\Teacher;
use App\Repository\BilimtrackLinkRequestRepository;
use App\Repository\TeacherRepository;
use Doctrine\DBAL\LockMode;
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
 * changed to another one, so the same file may be loaded again. There are two
 * exceptions, both for teachers only:
 *  --replace-empty  someone who signed in before the file was loaded got a new
 *                   empty account; their link moves from it to the one in the file;
 *  --relink         someone's Bilimtrack account was merged into another one;
 *                   their account here follows to the new id.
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

    /** The organizations people come from, by Bilimtrack id. */
    private const ORGANIZATIONS = [18 => 'Комтехно', 19 => 'МУИТ', 20 => 'КИТЭ'];

    public function __construct(
        private readonly EntityManagerInterface          $entityManager,
        private readonly BilimtrackLinkRequestRepository $linkRequestRepository,
        private readonly TeacherRepository               $teacherRepository,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'JSON file with the links')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check the file and print the counts, change nothing')
            ->addOption('replace-empty', null, InputOption::VALUE_NONE, 'Take a teacher\'s link away from an account that was never used')
            ->addOption('relink', null, InputOption::VALUE_NONE, 'Move a teacher linked to another Bilimtrack id to the id from the file');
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
        $holders = [];
        $previous = [];
        foreach (array_diff(array_keys($links), array_keys(self::SECTIONS)) as $unknown) {
            $errors[] = sprintf('Unknown section "%s".', $unknown);
        }
        foreach (self::SECTIONS as $section => [$class, $field]) {
            $entries = $links[$section] ?? [];
            if (!is_array($entries)) {
                $errors[] = sprintf('%s: expected an object.', $section);
                continue;
            }
            $teachers = 'teachers' === $section;
            [$new, $moved, $relinked, $sectionErrors] = $this->check(
                $section,
                $class,
                $field,
                $entries,
                $teachers && $input->getOption('replace-empty'),
                $teachers && $input->getOption('relink'),
            );
            $changes[$section] = $new;
            $holders += $moved;
            $previous[$section] = $relinked;
            $counts[] = sprintf('%s: %d new, %d already linked', $section, count(array_diff_key($new, $moved, $relinked)), count($entries) - count($new))
                .([] === $moved ? '' : sprintf(', %d moved', count($moved)))
                .([] === $relinked ? '' : sprintf(', %d relinked', count($relinked)));
            array_push($errors, ...$sectionErrors);
        }
        if ([] === $errors && [] !== ($links['organizations'] ?? [])) {
            $errors = $this->missingOrganizations($changes['organizations']);
        }

        if ([] !== $errors) {
            $io->error($errors);
            $io->text('Nothing was changed.');

            return Command::FAILURE;
        }

        $io->listing($counts);
        foreach ($holders as $bilimtrackId => $holder) {
            $io->text(sprintf('%d: account %d → account %d', $bilimtrackId, $holder->getId(), $changes['teachers'][$bilimtrackId]->getId()));
        }
        foreach ($previous['teachers'] as $bilimtrackId => $oldId) {
            /** @var Teacher $teacher */
            $teacher = $changes['teachers'][$bilimtrackId];
            $io->text(sprintf('account %d %s: %d → %d', $teacher->getId(), $teacher, $oldId, $bilimtrackId));
        }
        if ($input->getOption('dry-run')) {
            $io->note('Dry run, nothing was changed.');

            return Command::SUCCESS;
        }

        $this->entityManager->wrapInTransaction(function () use ($changes, $holders, $previous, $links) {
            foreach ($holders as $bilimtrackId => $holder) {
                // The person may be using the account right now. The lock keeps
                // new rows from referring to it until the link has moved.
                $this->entityManager->lock($holder, LockMode::PESSIMISTIC_WRITE);
                $this->entityManager->refresh($holder);
                if ($holder->getBilimtrackUserId() !== $bilimtrackId || $this->teacherRepository->isInUse($holder)) {
                    throw new \RuntimeException(sprintf('Account %d has just been used or linked anew. Nothing was changed.', $holder->getId()));
                }
                $holder->setBilimtrackUserId(null)->setBilimtrackWorkplaces(null);
            }
            // The id has to be free before another account takes it.
            $this->entityManager->flush();

            foreach ($changes as $section => $new) {
                [$class, $field] = self::SECTIONS[$section];
                $metadata = $this->entityManager->getClassMetadata($class);
                foreach ($new as $bilimtrackId => $entity) {
                    // A super admin may have approved a request since the check.
                    $this->entityManager->lock($entity, LockMode::PESSIMISTIC_WRITE);
                    $this->entityManager->refresh($entity);
                    if ($metadata->getFieldValue($entity, $field) !== ($previous[$section][$bilimtrackId] ?? null)) {
                        throw new \RuntimeException(sprintf('%s: the record for %d has just been linked. Nothing was changed.', $section, $bilimtrackId));
                    }
                    $metadata->setFieldValue($entity, $field, $bilimtrackId);
                }
            }
            $this->linkRequestRepository->removeFor(array_keys($links['teachers'] ?? []));
        });
        $io->success('Links are saved.');
        if ([] !== $holders) {
            $io->text('Empty accounts left without a link, to be cleaned up by hand:');
            $io->listing(array_map(static fn (Teacher $holder) => sprintf('%d %s', $holder->getId(), $holder), $holders));
        }

        return Command::SUCCESS;
    }

    /**
     * @param class-string $class
     * @param array<mixed> $entries
     *
     * @return array{array<int, object>, array<int, Teacher>, array<int, int>, string[]} by Bilimtrack id: entities to link,
     *     empty accounts that give it up, ids the entities had before; and what is wrong
     */
    private function check(string $section, string $class, string $field, array $entries, bool $replaceEmpty, bool $relink): array
    {
        $repository = $this->entityManager->getRepository($class);
        $metadata = $this->entityManager->getClassMetadata($class);
        $new = [];
        $moved = [];
        $relinked = [];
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
                $errors[] = $line.': there is no such record in this application.';
                continue;
            }
            $current = $metadata->getFieldValue($entity, $field);
            if ($current === $bilimtrackId) {
                continue;
            }
            if (null !== $current && !$relink) {
                $errors[] = sprintf('%s: already linked to %d.', $line, $current);
                continue;
            }
            $holder = $repository->findOneBy([$field => $bilimtrackId]);
            if ($holder instanceof Teacher) {
                if ($this->teacherRepository->isInUse($holder)) {
                    $errors[] = sprintf('%s: already linked to account %d, which is in use.', $line, $holder->getId());
                    continue;
                }
                if (!$replaceEmpty) {
                    $errors[] = sprintf('%s: already linked to account %d, which is empty (see --replace-empty).', $line, $holder->getId());
                    continue;
                }
                if (in_array($holder->getId(), $entries, true)) {
                    $errors[] = sprintf('%s: held by account %d, which is in the file itself.', $line, $holder->getId());
                    continue;
                }
                $moved[$bilimtrackId] = $holder;
            } elseif (null !== $holder) {
                $errors[] = $line.': this Bilimtrack id is already linked to another record.';
                continue;
            }
            if (null !== $current) {
                $relinked[$bilimtrackId] = $current;
            }
            $new[$bilimtrackId] = $entity;
        }

        return [$new, $moved, $relinked, $errors];
    }

    /**
     * Without its organization a teacher's workplaces would silently vanish.
     *
     * @param array<int, object> $new
     *
     * @return string[]
     */
    private function missingOrganizations(array $new): array
    {
        $errors = [];
        foreach (array_diff_key(self::ORGANIZATIONS, $new) as $bilimtrackId => $name) {
            if (null === $this->entityManager->getRepository(Organization::class)->findOneBy(['bilimtrackId' => $bilimtrackId])) {
                $errors[] = sprintf('Bilimtrack organization %d (%s) is not linked to any organization here, add it to the file.', $bilimtrackId, $name);
            }
        }

        return $errors;
    }
}
