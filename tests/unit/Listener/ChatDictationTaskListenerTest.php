<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Listener;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Listener\ChatDictationTaskListener;
use OCA\Assistant\Service\AssistantService;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ChatDictationTaskListenerTest extends TestCase {

	private AssistantService&MockObject $assistantService;
	private ChatDictationTaskListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->assistantService = $this->createMock(AssistantService::class);
		$this->listener = new ChatDictationTaskListener(
			$this->assistantService,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function getTask(string $customId, string $appId = Application::APP_ID): Task {
		return new Task(AudioToText::ID, ['input' => 42], $appId, 'user', $customId);
	}

	/**
	 * A successful chat-dictation task removes the transient wav from the
	 * user's assistant folder.
	 */
	public function testSuccessfulTaskDeletesTheDictationInputFile(): void {
		$this->assistantService->expects($this->once())
			->method('deleteInputFile')
			->with('user', 42);

		$this->listener->handle(new TaskSuccessfulEvent($this->getTask('chat-dictation:42')));
	}

	/**
	 * A failed chat-dictation task removes the wav too: the input is
	 * transient either way.
	 */
	public function testFailedTaskDeletesTheDictationInputFile(): void {
		$this->assistantService->expects($this->once())
			->method('deleteInputFile')
			->with('user', 42);

		$this->listener->handle(new TaskFailedEvent($this->getTask('chat-dictation:42'), 'oops'));
	}

	/**
	 * Tasks of another prefix or another app never trigger a deletion:
	 * a custom id collision must not delete files.
	 */
	public function testUnrelatedTasksAreIgnored(): void {
		$this->assistantService->expects($this->never())->method('deleteInputFile');

		$this->listener->handle(new TaskSuccessfulEvent($this->getTask('file-action:42')));
		$this->listener->handle(new TaskSuccessfulEvent($this->getTask('chat-dictation:42', 'other_app')));
	}

	/**
	 * An input file that is already gone is not an error.
	 */
	public function testMissingInputFileIsIgnored(): void {
		$this->assistantService->method('deleteInputFile')
			->willThrowException(new \OCP\Files\NotFoundException());

		$this->listener->handle(new TaskSuccessfulEvent($this->getTask('chat-dictation:42')));

		$this->addToAssertionCount(1);
	}
}
