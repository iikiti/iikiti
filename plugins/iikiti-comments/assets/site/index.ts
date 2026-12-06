import { Editor } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import Underline from '@tiptap/extension-underline';
import Superscript from '@tiptap/extension-superscript';
import Subscript from '@tiptap/extension-subscript';
import Link from '@tiptap/extension-link';
import Placeholder from '@tiptap/extension-placeholder';

interface CommentItem {
	id: number;
	targetId: number;
	parentId: number | null;
	rootId: number | null;
	depth: number;
	deleted: boolean;
	authorName: string | null;
	authorUrl: string | null;
	bodyHtml: string;
	createdAt: string | null;
	editedAt: string | null;
	isOwner: boolean;
}

interface CommentsListResponse {
	count: number;
	policy: {
		canPost: boolean;
		threadingEnabled: boolean;
		maxThreadDepth: number;
		allowUserEdit: boolean;
		allowUserDelete: boolean;
	};
	items: CommentItem[];
}

let cachedAuthToken: string | null = null;

async function getSessionAuthToken(isLoggedIn: boolean): Promise<string | null> {
	if (!isLoggedIn) {
		return null;
	}
	if (cachedAuthToken) {
		return cachedAuthToken;
	}
	try {
		const res = await fetch('/api/auth/session-token', {
			method: 'POST',
			headers: { Accept: 'application/json' },
			credentials: 'same-origin',
		});
		if (res.ok) {
			const data = (await res.json()) as { token?: string };
			if (typeof data.token === 'string' && data.token !== '') {
				cachedAuthToken = data.token;
				return cachedAuthToken;
			}
		}
	} catch {
		// Fall back to anonymous if session token exchange fails.
	}
	return null;
}

function mountTiptapEditor(textarea: HTMLTextAreaElement): Editor {
	const wrapper = document.createElement('div');
	wrapper.className = 'ik-tiptap-editor';

	const toolbar = document.createElement('div');
	toolbar.className = 'ik-tiptap-toolbar';
	toolbar.setAttribute('role', 'toolbar');
	toolbar.setAttribute('aria-label', 'Comment formatting');

	const editorMount = document.createElement('div');
	wrapper.appendChild(toolbar);
	wrapper.appendChild(editorMount);

	textarea.style.display = 'none';
	textarea.required = false;
	textarea.insertAdjacentElement('afterend', wrapper);

	const editor = new Editor({
		element: editorMount,
		extensions: [
			StarterKit.configure({
				heading: false,
				bulletList: false,
				orderedList: false,
				listItem: false,
				codeBlock: false,
				horizontalRule: false,
			}),
			Underline,
			Superscript,
			Subscript,
			Link.configure({
				openOnClick: false,
				autolink: true,
				HTMLAttributes: {
					rel: 'ugc nofollow noopener noreferrer',
				},
				validate: (href: string) => /^https?:\/\/|^mailto:/i.test(href),
			}),
			Placeholder.configure({
				placeholder: textarea.placeholder || 'Write a comment…',
			}),
		],
		content: textarea.value || '',
		editorProps: {
			// Block image/file paste and drop (out of scope for v1).
			handlePaste: (_view, event) => {
				const files = event.clipboardData?.files;
				if (files && files.length > 0) {
					return true;
				}
				return false;
			},
			handleDrop: (_view, event) => {
				const files = event.dataTransfer?.files;
				if (files && files.length > 0) {
					return true;
				}
				return false;
			},
		},
		onUpdate: ({ editor: ed }) => {
			textarea.value = ed.getHTML();
		},
	});

	const actions: Array<{ label: string; title: string; mark: string; run: () => void }> = [
		{ label: 'B', title: 'Bold', mark: 'bold', run: () => editor.chain().focus().toggleBold().run() },
		{ label: 'I', title: 'Italic', mark: 'italic', run: () => editor.chain().focus().toggleItalic().run() },
		{ label: 'U', title: 'Underline', mark: 'underline', run: () => editor.chain().focus().toggleUnderline().run() },
		{ label: 'S', title: 'Strikethrough', mark: 'strike', run: () => editor.chain().focus().toggleStrike().run() },
		{ label: 'x²', title: 'Superscript', mark: 'superscript', run: () => editor.chain().focus().toggleSuperscript().run() },
		{ label: 'x₂', title: 'Subscript', mark: 'subscript', run: () => editor.chain().focus().toggleSubscript().run() },
		{ label: '</>', title: 'Inline code', mark: 'code', run: () => editor.chain().focus().toggleCode().run() },
		{ label: '“', title: 'Quote', mark: 'blockquote', run: () => editor.chain().focus().toggleBlockquote().run() },
		{
			label: 'Link',
			title: 'Link',
			mark: 'link',
			run: () => {
				if (editor.isActive('link')) {
					editor.chain().focus().unsetLink().run();
					return;
				}
				const url = window.prompt('Enter URL (https:// or http://):');
				if (url && /^https?:\/\//i.test(url.trim())) {
					editor.chain().focus().setLink({ href: url.trim() }).run();
				}
			},
		},
	];

	const buttons: Array<{ btn: HTMLButtonElement; mark: string }> = [];
	for (const act of actions) {
		const btn = document.createElement('button');
		btn.type = 'button';
		btn.textContent = act.label;
		btn.title = act.title;
		btn.setAttribute('aria-pressed', 'false');
		btn.addEventListener('click', () => act.run());
		toolbar.appendChild(btn);
		buttons.push({ btn, mark: act.mark });
	}

	const syncToolbar = () => {
		for (const { btn, mark } of buttons) {
			btn.setAttribute('aria-pressed', editor.isActive(mark) ? 'true' : 'false');
		}
	};
	editor.on('selectionUpdate', syncToolbar);
	editor.on('transaction', syncToolbar);

	return editor;
}

function renderCommentTree(
	container: HTMLElement,
	items: CommentItem[],
	policy: CommentsListResponse['policy'],
	onReply: (comment: CommentItem) => void,
	onEdit: (comment: CommentItem) => void,
	onDelete: (comment: CommentItem) => void,
): void {
	container.innerHTML = '';
	if (items.length === 0) {
		const empty = document.createElement('p');
		empty.className = 'ik-comments-empty';
		empty.textContent = 'No comments yet.';
		container.appendChild(empty);
		return;
	}

	const byParent = new Map<number | null, CommentItem[]>();
	for (const item of items) {
		const key = item.parentId ?? null;
		const list = byParent.get(key) ?? [];
		list.push(item);
		byParent.set(key, list);
	}

	const renderNodes = (parentId: number | null, mount: HTMLElement) => {
		const children = byParent.get(parentId) ?? [];
		for (const comment of children) {
			const article = document.createElement('article');
			article.className = 'ik-comment-item';
			article.dataset.commentId = String(comment.id);

			const meta = document.createElement('div');
			meta.className = 'ik-comment-meta';
			const authorEl = document.createElement('strong');
			authorEl.textContent = comment.deleted ? '[deleted]' : (comment.authorName || 'Anonymous');
			meta.appendChild(authorEl);
			if (comment.createdAt) {
				const timeEl = document.createElement('time');
				timeEl.dateTime = comment.createdAt;
				timeEl.textContent = new Date(comment.createdAt).toLocaleString();
				meta.appendChild(timeEl);
			}
			article.appendChild(meta);

			const body = document.createElement('div');
			body.className = 'ik-comment-body';
			// Server-sanitized HTML from CommentHtmlSanitizer.
			body.innerHTML = comment.bodyHtml;
			article.appendChild(body);

			if (!comment.deleted) {
				const actions = document.createElement('div');
				actions.className = 'ik-comment-actions';

				if (policy.canPost && policy.threadingEnabled && comment.depth < policy.maxThreadDepth) {
					const replyBtn = document.createElement('button');
					replyBtn.type = 'button';
					replyBtn.className = 'ik-btn ik-btn-ghost';
					replyBtn.textContent = 'Reply';
					replyBtn.addEventListener('click', () => onReply(comment));
					actions.appendChild(replyBtn);
				}

				if (comment.isOwner && policy.allowUserEdit) {
					const editBtn = document.createElement('button');
					editBtn.type = 'button';
					editBtn.className = 'ik-btn ik-btn-ghost';
					editBtn.textContent = 'Edit';
					editBtn.addEventListener('click', () => onEdit(comment));
					actions.appendChild(editBtn);
				}

				if (comment.isOwner && policy.allowUserDelete) {
					const deleteBtn = document.createElement('button');
					deleteBtn.type = 'button';
					deleteBtn.className = 'ik-btn ik-btn-ghost';
					deleteBtn.textContent = 'Delete';
					deleteBtn.addEventListener('click', () => onDelete(comment));
					actions.appendChild(deleteBtn);
				}

				if (actions.childElementCount > 0) {
					article.appendChild(actions);
				}
			}

			const nested = byParent.get(comment.id) ?? [];
			if (nested.length > 0) {
				const repliesEl = document.createElement('div');
				repliesEl.className = 'ik-comment-replies';
				renderNodes(comment.id, repliesEl);
				article.appendChild(repliesEl);
			}

			mount.appendChild(article);
		}
	};

	renderNodes(null, container);
}

async function initCommentSection(section: HTMLElement): Promise<void> {
	const targetId = Number(section.dataset.targetId || '0');
	if (!targetId) {
		return;
	}

	const isLoggedIn = section.dataset.loggedIn === 'true';
	const listEl = section.querySelector<HTMLElement>('[data-iikiti-comments-list]');
	const countEl = section.querySelector<HTMLElement>('[data-iikiti-comments-count]');
	const form = section.querySelector<HTMLFormElement>('form[data-iikiti-form]');
	const replyBanner = section.querySelector<HTMLElement>('[data-iikiti-reply-banner]');
	const replyAuthorEl = section.querySelector<HTMLElement>('[data-iikiti-reply-author]');
	const cancelReplyBtn = section.querySelector<HTMLButtonElement>('[data-iikiti-cancel-reply]');
	const parentInput = form?.querySelector<HTMLInputElement>('input[name="parent_id"]') ?? null;

	const textarea = form?.querySelector<HTMLTextAreaElement>('textarea[data-iikiti-richtext-input]') ?? null;
	const editor = textarea ? mountTiptapEditor(textarea) : null;

	const clearReply = () => {
		if (parentInput) parentInput.value = '';
		if (replyBanner) replyBanner.hidden = true;
	};
	cancelReplyBtn?.addEventListener('click', clearReply);

	const loadComments = async () => {
		if (!listEl) return;
		const token = await getSessionAuthToken(isLoggedIn);
		const headers: Record<string, string> = { Accept: 'application/json' };
		if (token) {
			headers['X-AUTH-TOKEN'] = token;
		}
		const res = await fetch(`/api/comments/target/${targetId}`, { headers });
		if (!res.ok) {
			listEl.textContent = 'Unable to load comments.';
			return;
		}
		const data = (await res.json()) as CommentsListResponse;
		if (countEl) {
			countEl.textContent = `${data.count}`;
		}
		renderCommentTree(
			listEl,
			data.items,
			data.policy,
			(comment) => {
				if (parentInput) parentInput.value = String(comment.id);
				if (replyAuthorEl) replyAuthorEl.textContent = comment.authorName || 'Anonymous';
				if (replyBanner) replyBanner.hidden = false;
				editor?.commands.focus();
			},
			async (comment) => {
				const nextText = window.prompt('Edit your comment:', comment.bodyHtml.replace(/<[^>]+>/g, ''));
				if (nextText === null || nextText.trim() === '') return;
				const authToken = await getSessionAuthToken(isLoggedIn);
				const editHeaders: Record<string, string> = {
					Accept: 'application/json',
					'Content-Type': 'application/json',
				};
				if (authToken) editHeaders['X-AUTH-TOKEN'] = authToken;
				const editRes = await fetch(`/api/comments/${comment.id}`, {
					method: 'PATCH',
					headers: editHeaders,
					body: JSON.stringify({ body: nextText.trim() }),
				});
				if (editRes.ok) {
					await loadComments();
				}
			},
			async (comment) => {
				if (!window.confirm('Delete this comment?')) return;
				const authToken = await getSessionAuthToken(isLoggedIn);
				const delHeaders: Record<string, string> = { Accept: 'application/json' };
				if (authToken) delHeaders['X-AUTH-TOKEN'] = authToken;
				const delRes = await fetch(`/api/comments/${comment.id}`, {
					method: 'DELETE',
					headers: delHeaders,
				});
				if (delRes.ok) {
					await loadComments();
				}
			},
		);
	};

	await loadComments();

	if (form) {
		form.addEventListener('submit', async (event) => {
			event.preventDefault();
			const statusEl = form.querySelector<HTMLElement>('[data-iikiti-form-status]');

			if (editor && textarea) {
				textarea.value = editor.getHTML();
			}

			const prepareCaptcha = (form as unknown as { __iikitiPrepareCaptcha?: () => Promise<void> }).__iikitiPrepareCaptcha;
			if (prepareCaptcha) {
				await prepareCaptcha();
			}

			const formData = new FormData(form);
			const payload: Record<string, unknown> = {};
			formData.forEach((value, key) => {
				payload[key] = value;
			});

			const token = await getSessionAuthToken(isLoggedIn);
			const headers: Record<string, string> = {
				Accept: 'application/json',
				'Content-Type': 'application/json',
			};
			if (token) {
				headers['X-AUTH-TOKEN'] = token;
			}

			const refreshBootstrapToken = async () => {
				try {
					const bRes = await fetch(`/api/comments/bootstrap/${targetId}`, {
						headers: { Accept: 'application/json' },
					});
					if (bRes.ok) {
						const bData = (await bRes.json()) as { submissionToken?: string };
						const tokenInput = form.querySelector<HTMLInputElement>('input[name="_iikiti_form_token"]');
						if (tokenInput && typeof bData.submissionToken === 'string') {
							tokenInput.value = bData.submissionToken;
						}
					}
				} catch {
					// Ignore refresh error.
				}
			};

			try {
				const res = await fetch(`/api/comments/target/${targetId}`, {
					method: 'POST',
					headers,
					body: JSON.stringify(payload),
				});
				const data = (await res.json()) as { ok?: boolean; error?: string; message?: string };
				if (!res.ok || data.ok === false) {
					form.dispatchEvent(new CustomEvent('iikiti:form:submit-failed', { bubbles: true }));
					await refreshBootstrapToken();
					if (statusEl) {
						statusEl.setAttribute('role', 'alert');
						statusEl.textContent = data.error || 'Unable to submit comment.';
					}
					return;
				}
				form.dispatchEvent(new CustomEvent('iikiti:form:submit-success', { bubbles: true }));
				if (statusEl) {
					statusEl.setAttribute('role', 'status');
					statusEl.textContent = data.message || 'Comment submitted.';
				}
				form.reset();
				editor?.commands.clearContent();
				clearReply();
				await refreshBootstrapToken();
				await loadComments();
			} catch {
				if (statusEl) {
					statusEl.setAttribute('role', 'alert');
					statusEl.textContent = 'A network error occurred. Please try again.';
				}
			}
		});
	}
}

if (typeof document !== 'undefined') {
	const boot = () => {
		document.querySelectorAll<HTMLElement>('[data-iikiti-comments]').forEach((el) => {
			void initCommentSection(el);
		});
	};
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
}
