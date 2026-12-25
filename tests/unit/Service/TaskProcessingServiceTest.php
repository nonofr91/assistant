<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Service;

use OCA\Assistant\Service\AssistantService;
use OCA\Assistant\Service\TaskProcessingService;
use OCP\Files\IRootFolder;
use OCP\TaskProcessing\Exception\Exception;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class TaskProcessingServiceTest extends TestCase {

	private IManager&MockObject $taskProcessingManager;
	private IRootFolder&MockObject $rootFolder;
	private LoggerInterface&MockObject $logger;
	private AssistantService&MockObject $assistantService;
	private TaskProcessingService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->taskProcessingManager = $this->createMock(IManager::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->assistantService = $this->createMock(AssistantService::class);

		$this->service = new TaskProcessingService(
			$this->taskProcessingManager,
			$this->rootFolder,
			$this->logger,
			$this->assistantService,
		);
	}

	/**
	 * A file action without an explicit prefix keeps the 'file-action'
	 * custom id, which the file action listeners post-process.
	 */
	public function testRunFileActionDefaultsToFileActionCustomId(): void {
		$this->taskProcessingManager->expects($this->once())
			->method('scheduleTask')
			->willReturnCallback(function (Task $task): void {
				$this->assertSame('file-action:42', $task->getCustomId());
				$task->setId(1);
			});

		$this->assertSame(1, $this->service->runFileAction('user', 42, AudioToText::ID));
	}

	/**
	 * Callers that poll the task themselves pass their own prefix so the
	 * file action listeners skip the task (no result file, no notification).
	 */
	public function testRunFileActionUsesTheGivenCustomIdPrefix(): void {
		$this->taskProcessingManager->expects($this->once())
			->method('scheduleTask')
			->willReturnCallback(function (Task $task): void {
				$this->assertSame('chat-dictation:42', $task->getCustomId());
				$task->setId(1);
			});

		$this->assertSame(1, $this->service->runFileAction('user', 42, AudioToText::ID, 'chat-dictation'));
	}

	/**
	 * A malformed or over-long prefix is rejected before the task is
	 * scheduled.
	 */
	public function testRunFileActionRejectsAnInvalidCustomIdPrefix(): void {
		$this->taskProcessingManager->expects($this->never())->method('scheduleTask');

		$this->expectException(Exception::class);
		$this->service->runFileAction('user', 42, AudioToText::ID, 'BAD_PREFIX!');
	}

	/**
	 * When scheduling a chat-dictation task fails, the transient input wav
	 * is deleted: no task exists to trigger the cleanup listener.
	 */
	public function testRunFileActionDeletesDictationInputOnScheduleFailure(): void {
		$this->taskProcessingManager->method('scheduleTask')
			->willThrowException(new Exception('nope'));
		$this->assistantService->expects($this->once())
			->method('deleteInputFile')
			->with('user', 42);

		$this->expectException(Exception::class);
		$this->service->runFileAction('user', 42, AudioToText::ID, 'chat-dictation');
	}

	/**
	 * The same failure for a regular file action keeps the input file:
	 * it may still be reused by a manual retry.
	 */
	public function testRunFileActionKeepsInputOnScheduleFailureForOtherPrefixes(): void {
		$this->taskProcessingManager->method('scheduleTask')
			->willThrowException(new Exception('nope'));
		$this->assistantService->expects($this->never())->method('deleteInputFile');

		$this->expectException(Exception::class);
		$this->service->runFileAction('user', 42, AudioToText::ID);
	}
}
