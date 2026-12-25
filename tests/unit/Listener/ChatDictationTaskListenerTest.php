<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Tests\Unit\Listener;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Listener\ChatDictationTaskListener;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ChatDictationTaskListenerTest extends TestCase {

	private IRootFolder&MockObject $rootFolder;
	private ChatDictationTaskListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->listener = new ChatDictationTaskListener(
			$this->rootFolder,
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
		$file = $this->createMock(File::class);
		$file->expects($this->once())->method('delete');
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->with(42)->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with('user')->willReturn($userFolder);

		$this->listener->handle(new TaskSuccessfulEvent($this->getTask('chat-dictation:42')));
	}

	/**
	 * A failed chat-dictation task removes the wav too: the input is
	 * transient either way.
	 */
	public function testFailedTaskDeletesTheDictationInputFile(): void {
		$file = $this->createMock(File::class);
		$file->expects($this->once())->method('delete');
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->willReturn($file);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$this->listener->handle(new TaskFailedEvent($this->getTask('chat-dictation:42'), 'oops'));
	}

	/**
	 * Tasks of another prefix or another app never touch the user folder:
	 * a custom id collision must not delete files.
	 */
	public function testUnrelatedTasksAreIgnored(): void {
		$this->rootFolder->expects($this->never())->method('getUserFolder');

		$this->listener->handle(new TaskSuccessfulEvent($this->getTask('file-action:42')));
		$this->listener->handle(new TaskSuccessfulEvent($this->getTask('chat-dictation:42', 'other_app')));
	}

	/**
	 * An input file that is already gone is not an error.
	 */
	public function testMissingInputFileIsIgnored(): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->willReturn(null);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$this->listener->handle(new TaskSuccessfulEvent($this->getTask('chat-dictation:42')));

		$this->addToAssertionCount(1);
	}
}
