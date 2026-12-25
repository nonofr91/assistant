<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="input-area">
		<div v-if="loading.llmGeneration && notifyBannerDue && !notifyBannerDismissed"
			class="input-area__notify-banner"
			role="status">
			<span class="input-area__notify-banner__text">
				{{ notifyBannerText }}
			</span>
			<span class="input-area__notify-banner__actions">
				<NcButton class="input-area__notify-banner__notify"
					:title="notifyBtnTitle"
					variant="secondary"
					@click="$emit('background-notify')">
					<template #icon>
						<BellRingOutlineIcon v-if="isNotifyEnabled" />
						<BellOutlineIcon v-else />
					</template>
					{{ notifyBtnLabel }}
				</NcButton>
				<NcButton class="input-area__notify-banner__dismiss"
					:aria-label="dismissBtnAriaText"
					:title="dismissBtnAriaText"
					variant="tertiary"
					@click="dismissNotifyBanner">
					<template #icon>
						<CloseIcon :size="20" />
					</template>
				</NcButton>
			</span>
		</div>
		<DocumentPreviews v-if="multimodalChatAvailable && attachedFileIds.length > 0"
			:file-ids="attachedFileIds"
			@delete="onDeleteAttachedFile" />
		<div class="input-area__row">
			<input v-if="multimodalChatAvailable"
				ref="fileInput"
				type="file"
				multiple
				style="display: none;"
				@cancel.stop
				@change="onUploadFileSelected">
			<NcActions v-if="multimodalChatAvailable"
				class="input-area__attach"
				:aria-label="attachFileAriaText"
				:disabled="disabled || isUploading">
				<NcActionButton :close-after-click="true"
					:disabled="isUploading"
					@click="onUploadFromDevice">
					<template #icon>
						<UploadOutlineIcon :size="20" />
					</template>
					{{ uploadFromDeviceText }}
				</NcActionButton>
				<NcActionButton :close-after-click="true"
					:disabled="isUploading"
					@click="onChooseFromNextcloud">
					<template #icon>
						<FolderPlusOutlineIcon :size="20" />
					</template>
					{{ chooseFromNextcloudText }}
				</NcActionButton>
				<template #icon>
					<NcLoadingIcon v-if="isUploading" :size="20" />
					<PlusIcon v-else :size="20" />
				</template>
			</NcActions>
			<PlainTextEditor ref="richContenteditable"
				:class="{ 'input-area__thinking': loading.llmGeneration }"
				:model-value="chatContent"
				:auto-complete="() => {}"
				:link-auto-complete="false"
				:disabled="disabled"
				:placeholder="placeholder"
				:aria-label="placeholder"
				:maxlength="64_000"
				:multiline="isMobile"
				dir="auto"
				@paste="onPaste"
				@update:model-value="$emit('update:chatContent', $event)"
				@submit="onSubmitText" />
			<div class="input-area__button-box">
				<NcButton v-if="loading.llmGeneration"
					ref="stopGenerationButton"
					class="input-area__button-box__button"
					:aria-label="cancelGenerationAriaText"
					:title="cancelGenerationAriaText"
					variant="primary"
					@click="$emit('cancel-generation')">
					<template #icon>
						<StopIcon :size="20" />
					</template>
				</NcButton>
				<template v-else>
					<NcButton v-if="dictationAvailable"
						class="input-area__button-box__button"
						:aria-label="dictateBtnAriaText"
						:title="dictateBtnAriaText"
						:disabled="disabled || isUploading || isTranscribing"
						@click="startDictation">
						<template #icon>
							<NcLoadingIcon v-if="isTranscribing" :size="20" />
							<MicrophoneVariantIcon v-else :size="20" />
						</template>
					</NcButton>
					<AudioRecorderWrapper v-if="recorderVisible"
						ref="recorder"
						v-model:is-recording="isRecording"
						:compact="true"
						:disabled="disabled"
						:stop-title="dictationMode ? t('assistant', 'End recording and transcribe') : null"
						@new-recording="onNewRecording"
						@recording-ended="onRecordingEnded" />
					<NcButton v-else
						class="input-area__button-box__button"
						:aria-label="submitBtnAriaText"
						:disabled="disabled || isUploading || !chatContent.trim() || chatContentTooLong"
						variant="primary"
						@click="onSubmitText">
						<template #icon>
							<SendIcon :size="20" />
						</template>
					</NcButton>
				</template>
			</div>
		</div>
	</div>
</template>

<script>
import BellOutlineIcon from 'vue-material-design-icons/BellOutline.vue'
import BellRingOutlineIcon from 'vue-material-design-icons/BellRingOutline.vue'
import CloseIcon from 'vue-material-design-icons/Close.vue'
import FolderPlusOutlineIcon from 'vue-material-design-icons/FolderPlusOutline.vue'
import MicrophoneVariantIcon from 'vue-material-design-icons/MicrophoneVariant.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'
import SendIcon from 'vue-material-design-icons/Send.vue'
import StopIcon from 'vue-material-design-icons/Stop.vue'
import UploadOutlineIcon from 'vue-material-design-icons/UploadOutline.vue'

import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

import AudioRecorderWrapper from '../fields/AudioRecorderWrapper.vue'
import PlainTextEditor from '../fields/PlainTextEditor.vue'
import DocumentPreviews from './DocumentPreviews.vue'

import isMobile from '../../mixins/isMobile.js'
import { generateOcsUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { getFilePickerBuilder, showError, showInfo } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { MAX_ATTACHED_FILES, MAX_TEXT_INPUT_LENGTH, TASK_STATUS_STRING } from '../../constants.js'
import { cancelTask, getTask } from '../../assistant.js'
import { uploadInputFile } from '../../utils.js'

/*
maxlength calculation (just a rough estimate):
- 1600 characters
- ~400 words
- ~300 tokens
*/

export default {
	name: 'InputArea',

	components: {
		AudioRecorderWrapper,
		BellOutlineIcon,
		MicrophoneVariantIcon,
		BellRingOutlineIcon,
		CloseIcon,
		DocumentPreviews,
		FolderPlusOutlineIcon,
		PlusIcon,
		SendIcon,
		StopIcon,
		UploadOutlineIcon,
		NcActionButton,
		NcActions,
		NcButton,
		NcLoadingIcon,
		PlainTextEditor,
	},

	mixins: [
		isMobile,
	],

	props: {
		chatContent: {
			type: String,
			required: true,
		},
		loading: {
			type: Object,
			default: () => ({
				initialMessages: false,
				olderMessages: false,
				llmGeneration: false,
				titleGeneration: false,
				newHumanMessage: false,
				newSession: false,
				messageDelete: false,
				sessionDelete: false,
				taskPosition: null,
			}),
		},
		isNotifyEnabled: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'update:chatContent',
		'submit',
		'submit-audio',
		'background-notify',
		'cancel-generation',
	],

	data() {
		return {
			placeholderText: t('assistant', 'Type a message…'),
			thinkingText: t('assistant', 'Processing…'),
			scheduledText: t('assistant', 'Waiting…'),
			submitBtnAriaText: t('assistant', 'Submit'),
			notifyBannerText: t('assistant', 'You can close this page. Do you want to be notified when the reply is ready?'),
			notifyBtnLabel: t('assistant', 'Get notified'),
			notifyDisabledTitle: t('assistant', 'No notification'),
			notifyEnabledTitle: t('assistant', 'You will be notified'),
			dismissBtnAriaText: t('assistant', 'Dismiss'),
			notifyBannerDismissed: false,
			notifyBannerDue: false,
			notifyBannerTimer: null,
			cancelGenerationAriaText: t('assistant', 'Stop generating'),
			attachFileAriaText: t('assistant', 'Attach a file'),
			uploadFromDeviceText: t('assistant', 'Upload from device'),
			chooseFromNextcloudText: t('assistant', 'Select from Nextcloud'),
			isRecording: false,
			isUploading: false,
			isTranscribing: false,
			dictationMode: false,
			transcriptionPollTimer: null,
			isDestroyed: false,
			dictateBtnAriaText: t('assistant', 'Dictate text'),
			attachedFileIds: [],
			audioChatAvailable: loadState('assistant', 'audio_chat_available', false),
			sttAvailable: loadState('assistant', 'speech_to_text_available', false),
			multimodalChatAvailable: loadState('assistant', 'multimodal_chat_available', false),
			picker: (callback) => getFilePickerBuilder(t('assistant', 'Choose a file'))
				.setMultiSelect(true)
				.allowDirectories(false)
				.addButton({
					id: 'choose-input-file',
					label: t('assistant', 'Choose'),
					variant: 'primary',
					callback: callback(),
				})
				.build(),
		}
	},

	computed: {
		disabled() {
			return this.loading.llmGeneration || this.loading.olderMessages || this.loading.initialMessages || this.loading.newHumanMessage || this.loading.newSession
		},
		chatContentTooLong() {
			return this.chatContent.length > MAX_TEXT_INPUT_LENGTH || this.attachedFileIds.length > MAX_ATTACHED_FILES
		},
		placeholder() {
			return this.loading.llmGeneration
				? this.loading.llmRunning
					? this.thinkingText
					: this.scheduledText
						+ ((this.loading.taskPosition !== null && this.loading.taskPosition !== undefined)
							? ' ' + t('assistant', 'Task position: {position}', { position: this.loading.taskPosition })
							: '')
				: this.placeholderText
		},
		notifyBtnTitle() {
			return this.isNotifyEnabled
				? this.notifyEnabledTitle
				: this.notifyDisabledTitle
		},
		dictationAvailable() {
			return this.sttAvailable && !this.disabled && !this.isRecording && !this.dictationMode
		},
		recorderVisible() {
			return !this.disabled
				&& (this.isRecording || this.dictationMode || (this.audioChatAvailable && !this.chatContent))
		},
	},

	watch: {
		'loading.llmGeneration': function(generating) {
			clearTimeout(this.notifyBannerTimer)
			this.notifyBannerDue = false
			if (generating) {
				// quick generations finish before waiting becomes a problem
				this.notifyBannerTimer = setTimeout(() => {
					this.notifyBannerDue = true
				}, 12000)
				// the editor is disabled while generating: keep a focus anchor
				// inside the form so Escape stays scoped to it
				this.$nextTick(() => {
					this.$refs.stopGenerationButton?.$el?.focus()
				})
			} else {
				// the banner only makes sense for the current generation
				this.notifyBannerDismissed = false
				this.focus()
			}
		},
	},

	beforeUnmount() {
		this.isDestroyed = true
		clearTimeout(this.notifyBannerTimer)
		clearTimeout(this.transcriptionPollTimer)
	},

	mounted() {
		this.focus()
	},

	methods: {
		dismissNotifyBanner() {
			this.notifyBannerDismissed = true
		},
		onPaste(e) {
			if (!this.multimodalChatAvailable || e.clipboardData.files.length === 0) {
				return
			}
			e.preventDefault()
			this.uploadFiles(e.clipboardData.files)
		},
		focus() {
			this.$nextTick(() => {
				this.$refs.richContenteditable.focus()
			})
		},
		onNewRecording(blob) {
			if (this.dictationMode) {
				this.transcribeRecording(blob)
				return
			}
			uploadInputFile(new File([blob], 'chat-input.wav', { type: blob.type || 'audio/wav' })).then(response => {
				this.$emit('submit-audio', response.data.ocs.data.fileId)
			}).catch(error => {
				showError(
					t('assistant', 'Could not upload the recorded file')
					+ '. ' + t('assistant', 'Please try again and inform the server administrators if this issue persists.'),
				)
				console.error(error)
			})
		},
		startDictation() {
			this.dictationMode = true
			this.$nextTick(() => {
				const startPromise = this.$refs.recorder?.start()
				// start() reports mic failures itself; clear the mode if recording never began
				Promise.resolve(startPromise).then(() => {
					if (!this.isRecording) {
						this.dictationMode = false
					}
				}).catch(() => {
					this.dictationMode = false
				})
			})
		},
		onRecordingEnded() {
			this.dictationMode = false
		},
		async transcribeRecording(blob) {
			this.isTranscribing = true
			let fileId = null
			let taskId = null
			try {
				const upload = await uploadInputFile(new File([blob], 'chat-input.wav', { type: blob.type || 'audio/wav' }))
				fileId = upload.data.ocs.data.fileId
				const schedule = await axios.post(
					generateOcsUrl('/apps/assistant/api/v1/file-action/{fileId}/core:audio2text', { fileId }),
					{ customIdPrefix: 'chat-dictation' },
				)
				taskId = schedule.data.ocs.data.taskId
				const transcript = await this.pollTranscriptionTask(taskId)
				const text = (transcript ?? '').trim()
				if (text) {
					// chatContent may have been submitted while transcribing:
					// appending then seeds the next message, which is the least
					// surprising outcome for the user
					this.$emit('update:chatContent', this.chatContent ? this.chatContent + ' ' + text : text)
				} else if (!this.isDestroyed) {
					showInfo(t('assistant', 'No speech was detected in the recording'))
				}
				if (!this.isDestroyed) {
					this.focus()
				}
			} catch (error) {
				if (taskId !== null) {
					// release the task queue slot if the task is still pending;
					// a finished task ignores the cancel request
					cancelTask(taskId).catch(() => {})
				}
				if (fileId !== null) {
					// the client gave up on this dictation: its transient input
					// file must not linger in the assistant folder
					axios.delete(generateOcsUrl('/apps/assistant/api/v1/input-file/{fileId}', { fileId }))
						.catch(() => {})
				}
				if (!this.isDestroyed) {
					showError(
						t('assistant', 'Could not transcribe the recorded audio')
						+ '. ' + t('assistant', 'Please try again and inform the server administrators if this issue persists.'),
					)
				}
				console.error(error)
			} finally {
				this.isTranscribing = false
			}
		},
		pollTranscriptionTask(taskId) {
			const MAX_ATTEMPTS = 300
			const POLL_INTERVAL_MS = 1000
			const MAX_CONSECUTIVE_FAILURES = 2
			const poll = (resolve, reject, attempts, failures) => {
				getTask(taskId)
					.then(response => {
						if (this.isDestroyed) {
							reject(new Error('Polling cancelled'))
							return
						}
						const task = response.data?.ocs?.data?.task
						if (!task) {
							reject(new Error('Empty task response'))
							return
						}
						if (task.status === TASK_STATUS_STRING.successful) {
							resolve(task.output?.output)
						} else if (task.status === TASK_STATUS_STRING.failed || task.status === TASK_STATUS_STRING.cancelled) {
							reject(new Error(task.userFacingErrorMessage || 'Transcription task failed'))
						} else if (attempts >= MAX_ATTEMPTS) {
							reject(new Error('Transcription task timed out'))
						} else {
							this.transcriptionPollTimer = setTimeout(() => poll(resolve, reject, attempts + 1, 0), POLL_INTERVAL_MS)
						}
					})
					.catch(error => {
						// tolerate a couple of transient poll failures before giving up
						if (this.isDestroyed || failures >= MAX_CONSECUTIVE_FAILURES) {
							reject(error)
						} else {
							this.transcriptionPollTimer = setTimeout(() => poll(resolve, reject, attempts + 1, failures + 1), POLL_INTERVAL_MS)
						}
					})
			}
			return new Promise((resolve, reject) => poll(resolve, reject, 0, 0))
		},
		onSubmitText(e) {
			if (!this.chatContentTooLong && !this.isUploading && !this.isRecording) {
				this.$emit('submit', this.attachedFileIds)
				this.attachedFileIds = []
			}
		},
		onUploadFromDevice() {
			this.$refs.fileInput.click()
		},
		onUploadFileSelected() {
			this.uploadFiles(this.$refs.fileInput.files)
				.finally(() => {
					this.$refs.fileInput.value = ''
				})
		},
		uploadFiles(files) {
			if (!files || files.length === 0) {
				return Promise.resolve()
			}
			this.isUploading = true
			return Promise.all(Array.from(files).map(f => uploadInputFile(f)))
				.then((responses) => {
					const fileIds = responses.map(response => response.data.ocs.data.fileId)
					this.attachedFileIds = [...this.attachedFileIds, ...fileIds]
				})
				.catch((error) => {
					showError(t('assistant', 'Could not upload the file'))
					console.error(error)
				})
				.finally(() => {
					this.isUploading = false
				})
		},
		async onChooseFromNextcloud() {
			await this.picker(this.pickerSubmitted).pick()
		},
		pickerSubmitted() {
			return (nodes) => {
				if (!nodes || nodes.length === 0 || !nodes[0].path) {
					showError(t('assistant', 'No file selected'))
					return
				}
				const fileIds = nodes.map(node => node.fileid)
				this.attachedFileIds = Array.from(new Set([...this.attachedFileIds, ...fileIds]))
			}
		},
		onDeleteAttachedFile(fileId) {
			this.attachedFileIds = this.attachedFileIds.filter(id => id !== fileId)
		},
	},
}
</script>

<style lang="scss">
[id$='-tribute'][id*='nc-rich-contenteditable-'][role='listbox'] {
	z-index: 9999;
}
</style>

<style lang="scss" scoped>
:deep(.rich-contenteditable) {
	width: 100% !important;

	.rich-contenteditable__input {
		// TODO or fix in nc/vue
		padding-top: 4px !important;
		padding-bottom: 4px !important;

		min-height: var(--default-clickable-area) !important;
		line-height: 22px !important;
	}
}

:deep(.rich-contenteditable__input--disabled) {
	border-radius: var(--border-radius-large) !important;
	cursor: default !important;
}

.input-area {
	display: flex;
	flex-direction: column;
	gap: 4px;

	&__row {
		display: flex;
		flex-direction: row;
		align-items: end;
		gap: 4px;
	}

	:deep(&__thinking > div) {
		font-style: italic;
		animation: breathing 2s linear infinite normal;
	}
	@media (prefers-reduced-motion: reduce) {
		:deep(&__thinking > div) {
			animation: none;
		}
	}

	&__button-box {
		display: flex;
		flex-direction: column;
		justify-content: end;

		&__button {
			height: fit-content;
		}
	}

	&__notify-banner {
		display: flex;
		flex-direction: row;
		align-items: center;
		justify-content: space-between;
		gap: var(--default-grid-baseline);
		padding: 4px 4px 4px calc(2 * var(--default-grid-baseline));
		border-radius: var(--border-radius-large);
		background-color: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);

		&__text {
			flex: 1 1 auto;
			min-width: 0;
		}

		&__actions {
			display: flex;
			flex-direction: row;
			align-items: center;
			gap: var(--default-grid-baseline);
			flex-shrink: 0;
		}

		// the custom classes land on the NcButton root elements
		&__notify {
			background-color: transparent;
			color: var(--color-primary-element-light-text);
		}

		&__dismiss {
			background-color: transparent;
			color: var(--color-primary-element-light-text);
		}
	}
}

@keyframes breathing {
	0% {
		border-color: var(--color-main-text);
	}
	50% {
		border-color: var(--color-border-maxcontrast);
	}
	100% {
		border-color: var(--color-main-text);
	}
}
</style>
