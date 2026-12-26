<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Assistant\Listener;

use OCA\Assistant\AppInfo\Application;
use OCA\Assistant\Service\AssistantService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use Psr\Log\LoggerInterface;

/**
 * The wav uploaded for voice dictation is a transient task input, not a
 * user document: once the transcription task ends (success or failure),
 * the file can be removed.
 *
 * @template-implements IEventListener<TaskSuccessfulEvent|TaskFailedEvent>
 */
class ChatDictationTaskListener implements IEventListener {

	public function __construct(
		private AssistantService $assistantService,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof TaskSuccessfulEvent) && !($event instanceof TaskFailedEvent)) {
			return;
		}

		$task = $event->getTask();
		if ($task->getAppId() !== Application::APP_ID) {
			return;
		}
		$customId = $task->getCustomId();
		if ($customId === null || preg_match('/^chat-dictation:(\d+)$/', $customId, $matches) !== 1) {
			return;
		}

		$inputFileId = (int)$matches[1];
		try {
			// deleteInputFile only accepts files sitting directly inside the
			// assistant data folder — a customId pointing at anything else is
			// not ours to remove
			$this->assistantService->deleteInputFile($task->getUserId(), $inputFileId);
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to delete the dictation input file', [
				'fileId' => $inputFileId,
				'exception' => $e,
			]);
		}
	}
}
