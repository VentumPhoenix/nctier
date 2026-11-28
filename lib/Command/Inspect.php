<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Command;

use OCA\NcTier\Db\EventLog;
use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Placeholder\InvalidPlaceholderException;
use OCA\NcTier\Service\PlaceholderProvider;
use OCA\NcTier\Storage\TieringWrapper;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Inspect extends Command {
	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly PlaceholderProvider $placeholders,
		private readonly FileIndex $index,
		private readonly ObjectRepository $objects,
		private readonly EventLog $events,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nctier:inspect')
			->setDescription('Show the tiering state of a file')
			->addArgument('path', InputArgument::REQUIRED, 'Path like "alice/files/Photos/a.jpg"');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$node = $this->rootFolder->get('/' . ltrim((string)$input->getArgument('path'), '/'));
		} catch (NotFoundException) {
			$output->writeln('<error>Not found</error>');
			return 1;
		}
		if (!$node instanceof File) {
			$output->writeln('<error>Not a file</error>');
			return 1;
		}
		$output->writeln('File id:   ' . $node->getId());
		$output->writeln('Size:      ' . $node->getSize() . ' bytes, mtime ' . gmdate('c', $node->getMTime()));
		$wrapper = $node->getStorage()->getInstanceOfStorage(TieringWrapper::class);
		if (!$wrapper instanceof TieringWrapper) {
			$output->writeln('Storage:   not wrapped by nctier');
			return 0;
		}
		$physical = $wrapper->physicalPath($node->getInternalPath());
		$output->writeln('On disk:   ' . $physical);
		try {
			$placeholder = $this->placeholders->files()->readFromPath($physical);
			if ($placeholder === null) {
				$output->writeln('Content:   local (not a placeholder)');
			} else {
				$output->writeln('Content:   PLACEHOLDER for object ' . $placeholder->objectKey . ' in store ' . $placeholder->storeId);
				$output->writeln('           sha256 ' . $placeholder->sha256);
				$allocated = \OCA\NcTier\Placeholder\PlaceholderFile::allocatedBytes($physical);
				$output->writeln('           ' . ($allocated === null ? 'allocation unknown' : $allocated . ' bytes allocated on disk'));
			}
		} catch (InvalidPlaceholderException $e) {
			$output->writeln('<error>Content:   DAMAGED PLACEHOLDER: ' . $e->getMessage() . '</error>');
		}

		$row = $this->index->get($node->getId());
		if ($row === null) {
			$output->writeln('Index:     hot (no entry)');
		} else {
			$output->writeln('Index:     ' . FileState::name($row->state) . ', object #' . $row->objectId . ', updated ' . gmdate('c', $row->updatedAt));
			$object = $this->objects->find($row->objectId);
			if ($object !== null) {
				$output->writeln(sprintf('Object:    #%d %s, %s, verified %s', $object->id, $object->objectKey, ObjectState::name($object->state),
					$object->verifiedAt === null ? 'never' : gmdate('c', $object->verifiedAt)));
			}
		}
		foreach ($this->events->forFile($node->getId(), 10) as $event) {
			$output->writeln(sprintf('  %s  %-16s %s', gmdate('Y-m-d H:i:s', $event['ts']), $event['action'], $event['details'] ?? ''));
		}
		return 0;
	}
}
