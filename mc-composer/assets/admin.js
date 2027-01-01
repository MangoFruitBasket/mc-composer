/* global jQuery, wp, MCC */
jQuery(function ($) {
	var $items = $('#mcc-items');
	if (!$items.length) { return; }

	var editorSettings = {
		tinymce: {
			wpautop: true,
			menubar: false,
			height: 170,
			toolbar1: 'bold,italic,bullist,numlist,link,unlink,undo,redo'
		},
		quicktags: { buttons: 'strong,em,link,ul,ol,li' },
		mediaButtons: false
	};

	function uid() { return 'n' + Date.now().toString(36) + Math.floor(Math.random() * 1000); }
	function textId($item) { return 'mcc_text_' + $item.data('key'); }

	function initEditor($item) {
		if (wp.editor && wp.editor.initialize) { wp.editor.initialize(textId($item), editorSettings); }
	}
	function removeEditor($item) {
		var id = textId($item);
		if (window.tinymce && window.tinymce.get(id)) { window.tinymce.get(id).save(); }
		if (wp.editor && wp.editor.remove) { wp.editor.remove(id); }
	}
	function renumber() {
		$items.children('.mcc-item').each(function (i) { $(this).find('.mcc-item-num').text((i + 1) + '.'); });
	}
	function addItem() {
		var key = uid();
		var $item = $($('#tmpl-mcc-item').html().replace(/__ID__/g, key));
		$items.append($item);
		initEditor($item);
		renumber();
		$('html, body').animate({ scrollTop: $item.offset().top - 60 }, 200);
		$item.find('.mcc-heading').trigger('focus');
	}

	$items.children('.mcc-item').each(function () { initEditor($(this)); });
	renumber();

	$('.mcc-add-item').on('click', addItem);

	// Remove / move / fold an item.
	$items.on('click', '.mcc-remove-item', function () {
		if (!window.confirm(MCC.confirmItem)) { return; }
		var $item = $(this).closest('.mcc-item');
		removeEditor($item);
		$item.remove();
		if (!$items.children('.mcc-item').length) { addItem(); }
		renumber();
	});
	$items.on('click', '.mcc-up, .mcc-down', function () {
		var $item = $(this).closest('.mcc-item');
		var up = $(this).hasClass('mcc-up');
		var $other = up ? $item.prev('.mcc-item') : $item.next('.mcc-item');
		if (!$other.length) { return; }
		removeEditor($item); // an editor cannot be moved in the page, so rebuild it
		if (up) { $item.insertBefore($other); } else { $item.insertAfter($other); }
		initEditor($item);
		renumber();
	});
	$items.on('click', '.mcc-toggle', function () {
		$(this).closest('.mcc-item').toggleClass('mcc-folded');
	});
	$items.on('input', '.mcc-heading', function () {
		var v = $(this).val().trim();
		$(this).closest('.mcc-item').find('.mcc-item-title').text(v || MCC.untitled);
	});

	// Drag to reorder.
	if ($.fn.sortable) {
		$items.sortable({
			handle: '.mcc-item-bar',
			cancel: 'button, input',
			axis: 'y',
			placeholder: 'mcc-item-placeholder',
			start: function (e, ui) { removeEditor(ui.item); ui.placeholder.height(ui.item.outerHeight()); },
			stop: function (e, ui) { initEditor(ui.item); renumber(); }
		});
	}

	// Photo.
	function setPhoto($item, id, src) {
		var $preview = $item.find('.mcc-photo-preview').empty();
		if (id) { $preview.append($('<img alt="">').attr('src', src)); }
		$item.find('.mcc-image-id').val(id);
		$item.find('.mcc-remove-image').prop('hidden', !id);
	}
	$items.on('click', '.mcc-pick-image', function () {
		var $item = $(this).closest('.mcc-item');
		var frame = wp.media({ title: MCC.pickImage, button: { text: MCC.useThis }, library: { type: 'image' }, multiple: false });
		frame.on('select', function () {
			var a = frame.state().get('selection').first().toJSON();
			var thumb = (a.sizes && (a.sizes.medium || a.sizes.large || a.sizes.full)) ? (a.sizes.medium || a.sizes.large || a.sizes.full).url : a.url;
			setPhoto($item, a.id, thumb);
		});
		frame.open();
	});
	$items.on('click', '.mcc-remove-image', function () {
		setPhoto($(this).closest('.mcc-item'), 0);
	});

	// Buttons.
	function addButton($item) {
		var html = $('#tmpl-mcc-button').html().replace(/__ID__/g, $item.data('key')).replace(/__B__/g, uid());
		var $row = $(html);
		$item.find('.mcc-button-rows').append($row);
		return $row;
	}
	$items.on('click', '.mcc-add-button', function () {
		addButton($(this).closest('.mcc-item')).find('.mcc-btn-label').trigger('focus');
	});
	$items.on('click', '.mcc-remove-button', function () {
		$(this).closest('.mcc-button-row').remove();
	});
	$items.on('click', '.mcc-pick-file', function () {
		var $row = $(this).closest('.mcc-button-row');
		var frame = wp.media({ title: MCC.pickFile, button: { text: MCC.useThis }, multiple: false });
		frame.on('select', function () {
			var a = frame.state().get('selection').first().toJSON();
			$row.find('.mcc-btn-url').val(a.url);
			if (!$row.find('.mcc-btn-label').val().trim()) { $row.find('.mcc-btn-label').val(a.title || a.filename || ''); }
		});
		frame.open();
	});

	// Make sure all editors' text is copied into the form before any submit.
	var $form = $('#mcc-form');
	$form.on('submit', function () {
		if (window.tinymce) { window.tinymce.triggerSave(); }
		$('#mcc_confirm').val('');
	});

	// Changes since the page was loaded, so that picking another draft does not lose them unnoticed.
	var changed = false;
	$form.on('input change', function () { changed = true; });
	$form.on('click', '.mcc-add-item, .mcc-remove-item, .mcc-up, .mcc-down, .mcc-pick-image, .mcc-remove-image, .mcc-remove-button, .mcc-pick-file', function () { changed = true; });
	$items.on('sortupdate', function () { changed = true; });
	function hasChanges() {
		return changed || !!(window.tinymce && $items.find('.mcc-text').filter(function () {
			var ed = window.tinymce.get(this.id);
			return ed && ed.isDirty();
		}).length);
	}

	// Pick article: fills an item with a published article.
	var $articles = $('#mcc-articles');
	var $articleSearch = $('#mcc-article-search');
	var $articleList = $('#mcc-article-list');
	var $articleStatus = $('#mcc-article-status');
	var $articleMore = $('#mcc-article-more');
	var $articleItem = null; // the item that is being filled
	var articlePage = 1;
	var articleRequest = 0;  // only the answer to the last request counts
	var articleTimer;

	function loadArticles(page) {
		var request = ++articleRequest;
		articlePage = page;
		if (page === 1) { $articleList.empty(); }
		$articleMore.prop('hidden', true);
		$articleStatus.text(MCC.loading);
		$.post(MCC.ajaxUrl, { action: 'mcc_articles', _ajax_nonce: MCC.articleNonce, search: $articleSearch.val().trim(), page: page }).done(function (res) {
			if (request !== articleRequest) { return; }
			if (!res || !res.success) {
				$articleStatus.text(MCC.articleError);
				return;
			}
			res.data.articles.forEach(function (a) {
				var $photo = $('<span class="mcc-article-photo">');
				if (a.image) { $photo.append($('<img alt="">').attr('src', a.preview)); } else { $photo.text(MCC.noPhoto); }
				$('<button type="button" class="mcc-article">').data('article', a).append(
					$photo,
					$('<span class="mcc-article-info">').append(
						$('<strong>').text(a.title || MCC.untitled),
						$('<span class="mcc-hint">').text(a.date),
						$('<span class="mcc-article-intro">').text(a.intro)
					)
				).appendTo($articleList);
			});
			$articleStatus.text($articleList.children().length ? '' : MCC.noArticles);
			$articleMore.prop('hidden', !res.data.more);
		}).fail(function () {
			if (request === articleRequest) { $articleStatus.text(MCC.articleError); }
		});
	}
	function closeArticles() {
		clearTimeout(articleTimer);
		articleRequest++;
		$articles.prop('hidden', true);
		$articleItem.find('.mcc-pick-article').trigger('focus');
	}
	function itemText($item) {
		var ed = window.tinymce && window.tinymce.get(textId($item));
		return ed && !ed.isHidden() ? ed.getContent() : $item.find('.mcc-text').val();
	}
	function itemFilled($item) {
		return !!($item.find('.mcc-heading').val().trim() || itemText($item).trim() || +$item.find('.mcc-image-id').val() ||
			$item.find('.mcc-button-row input').filter(function () { return this.value.trim(); }).length);
	}
	function fillItem($item, a) {
		var html = a.intro ? $('<div>').append($('<p>').text(a.intro)).html() : '';
		var ed = window.tinymce && window.tinymce.get(textId($item));
		$item.find('.mcc-heading').val(a.title).trigger('input');
		setPhoto($item, a.image, a.preview);
		if (ed && !ed.isHidden()) { ed.setContent(html); } else { $item.find('.mcc-text').val(html); }
		$item.find('.mcc-button-rows').empty();
		var $row = addButton($item);
		$row.find('.mcc-btn-label').val(MCC.articleLabel);
		$row.find('.mcc-btn-url').val(a.url);
		changed = true;
	}
	$items.on('click', '.mcc-pick-article', function () {
		$articleItem = $(this).closest('.mcc-item');
		$articleSearch.val('');
		$articles.prop('hidden', false);
		$articleSearch.trigger('focus');
		loadArticles(1);
	});
	$articleSearch.on('input', function () {
		clearTimeout(articleTimer);
		articleTimer = setTimeout(function () { loadArticles(1); }, 300);
	});
	$articleMore.on('click', function () { loadArticles(articlePage + 1); });
	$articleList.on('click', '.mcc-article', function () {
		if (itemFilled($articleItem) && !window.confirm(MCC.replaceItem)) { return; }
		fillItem($articleItem, $(this).data('article'));
		closeArticles();
	});
	$articles.on('click', function (e) {
		if (e.target === this || $(e.target).is('.mcc-modal-cancel')) { closeArticles(); }
	});
	$(document).on('keydown', function (e) { if (e.key === 'Escape' && !$articles.prop('hidden')) { closeArticles(); } });

	// Drafts: picking one opens it.
	var $open = $('#mcc_open');
	var opened = $open.val();
	$open.on('change', function () {
		if (hasChanges() && !window.confirm(MCC.unsaved)) {
			$open.val(opened);
			return;
		}
		$('#mcc-drafts-form')[0].submit();
	});
	$('.mcc-cancel-plan').on('submit', function (e) {
		if (!window.confirm(MCC.confirmPlan) || (hasChanges() && !window.confirm(MCC.unsaved))) { e.preventDefault(); }
	});
	$('#mcc-delete-draft').on('click', function (e) {
		if (!window.confirm(MCC.confirmDraft)) { e.preventDefault(); }
	});

	// Subject and every item heading are required before a test or a real send.
	// A standalone template (its own fixed text) does not use the items, so only the subject counts.
	function standalone() {
		return $('#mcc_template option:selected').data('standalone') == 1; // eslint-disable-line eqeqeq
	}
	$('#mcc_template').on('change', function () {
		$('.mcc-standalone-hint').prop('hidden', !standalone());
	});
	function titlesMissing() {
		var $empty = $();
		var $subject = $('#mcc_subject');
		if (!$subject.val().trim()) { $empty = $empty.add($subject); }
		if (!standalone()) {
			$items.find('.mcc-heading').each(function () {
				if (!$(this).val().trim()) { $empty = $empty.add(this); }
			});
		}
		$form.find('.mcc-missing').removeClass('mcc-missing');
		$('#mcc-titles-notice').remove();
		if (!$empty.length) { return false; }
		$empty.addClass('mcc-missing');
		$empty.closest('.mcc-item').removeClass('mcc-folded');
		$('<div id="mcc-titles-notice" class="notice notice-error"><p></p></div>')
			.find('p').text(MCC.needTitles).end()
			.insertBefore($form);
		$('html, body').animate({ scrollTop: $empty.first().offset().top - 90 }, 200);
		$empty.first().trigger('focus');
		return true;
	}
	$form.on('input', '.mcc-missing', function () {
		if ($(this).val().trim()) { $(this).removeClass('mcc-missing'); }
	});
	// Mailchimp or Laposta: the choice is only on the page when Laposta is switched on.
	var $provider = $('#mcc-provider');
	function showNotice(text, $at) {
		$('#mcc-titles-notice').remove();
		$('<div id="mcc-titles-notice" class="notice notice-error"><p></p></div>').find('p').text(text).end().insertBefore($form);
		$('html, body').animate({ scrollTop: $at.offset().top - 90 }, 200);
	}
	function providerMissing() {
		if (!$provider.length || $provider.find('input:checked').length) { return false; }
		$provider.addClass('mcc-missing');
		showNotice(MCC.needProvider, $provider);
		$provider.find('input:enabled').first().trigger('focus');
		return true;
	}
	$provider.on('change', 'input', function () {
		$provider.removeClass('mcc-missing');
		$('#mcc-titles-notice').remove();
	});
	$form.find('button[name="mcc_do"][value="test"]').on('click', function (e) {
		if (titlesMissing() || providerMissing()) { e.preventDefault(); }
	});

	// Planner: only for Laposta. With Mailchimp it stays visible while a date is filled in, so it can be cleared.
	var $planner = $('#mcc-planner');
	var $date = $('#mcc_send_date');
	var $time = $('#mcc_send_time');
	function halfTyped() { return $planner.find('input').filter(function () { return this.validity.badInput; }).length > 0; }
	function hasPlan() { return $planner.length > 0 && (!!$date.val() || !!$time.val() || halfTyped()); }
	function withMailchimp() { return $provider.find('input:checked').val() === 'mailchimp'; }
	function showPlanner() {
		$planner.prop('hidden', withMailchimp() && !hasPlan());
		$('#mcc-send-button').text(hasPlan() ? MCC.planButton : MCC.sendButton);
	}
	$planner.on('input change', 'input', showPlanner);
	$provider.on('change', 'input', showPlanner);
	$('#mcc-plan-clear').on('click', function () {
		$date.val('');
		$time.val('').trigger('change');
	});
	showPlanner();
	function planWrong() {
		if (!hasPlan()) { return false; }
		if (withMailchimp()) {
			showNotice(MCC.planLaposta, $planner);
			return true;
		}
		if (!$date.val() || !$time.val()) {
			showNotice(MCC.needPlan, $planner);
			return true;
		}
		return false;
	}
	// The site's own clock time, so no time zone conversion here.
	function planText() {
		var d = $date.val().split('-');
		var t = $time.val().split(':');
		return new Date(Date.UTC(+d[0], d[1] - 1, +d[2], +t[0], +t[1])).toLocaleString(MCC.locale, {
			timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit'
		});
	}

	// Emoji picker: puts the emoji where the cursor is in the subject.
	var $subjectField = $('#mcc_subject');
	var subjectField = $subjectField[0];
	var $emoji = $('#mcc-emoji');
	var $emojiToggle = $('.mcc-emoji-toggle');
	var $emojiSearch = $('#mcc-emoji-search');
	var $emojiList = $emoji.find('.mcc-emoji-list');
	var $emojiStatus = $emoji.find('.mcc-emoji-status');
	var emojis = null; // [character, search words, group]
	var caretKnown = false; // before the first visit to the field the cursor is "at the start"
	var RECENT = 'mcc_recent_emoji';
	$subjectField.on('focus', function () { caretKnown = true; });

	function recentEmoji() {
		try {
			var list = JSON.parse(window.localStorage.getItem(RECENT) || '[]');
			return Array.isArray(list) ? list.filter(function (c) { return typeof c === 'string'; }) : [];
		} catch (e) { return []; }
	}
	function keepRecent(c) {
		var list = [c].concat(recentEmoji().filter(function (x) { return x !== c; })).slice(0, 16);
		try { window.localStorage.setItem(RECENT, JSON.stringify(list)); } catch (e) { /* storage off: no history */ }
	}
	function emojiSection(title, list) {
		if (!list.length) { return; }
		var $grid = $('<span class="mcc-emoji-grid">');
		list.forEach(function (e) {
			$('<button type="button">').text(e[0]).attr({ title: e[1].split('|')[0], 'aria-label': e[1].split('|')[0] }).appendTo($grid);
		});
		$emojiList.append($('<span class="mcc-emoji-title">').text(title), $grid);
	}
	function plain(s) { return s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
	function showEmoji() {
		if (!emojis) { return; }
		var words = plain($emojiSearch.val()).split(/\s+/).filter(Boolean);
		$emojiList.empty().scrollTop(0);
		$emojiStatus.text('');
		if (words.length) {
			// Every typed word must be the start of a word in the names or keywords.
			var found = emojis.filter(function (e) {
				return words.every(function (w) { return e.search.indexOf(' ' + w) !== -1; });
			}).slice(0, 200);
			emojiSection(MCC.emojiResults, found);
			if (!found.length) { $emojiStatus.text(MCC.emojiNone); }
			return;
		}
		var byChar = {};
		emojis.forEach(function (e) { byChar[e[0]] = e; });
		emojiSection(MCC.emojiRecent, recentEmoji().map(function (c) { return byChar[c]; }).filter(Boolean));
		MCC.emojiGroups.forEach(function (title, g) {
			emojiSection(title, emojis.filter(function (e) { return e[2] === g; }));
		});
	}
	function loadEmoji() {
		if (emojis) { showEmoji(); return; }
		$emojiStatus.text(MCC.loading);
		$.getJSON(MCC.emojiUrl).done(function (data) {
			data.forEach(function (e) { e.search = ' ' + plain(e[1]).replace(/[^a-z0-9+]+/g, ' '); });
			emojis = data;
			showEmoji();
		}).fail(function () { $emojiStatus.text(MCC.emojiError); });
	}
	function closeEmoji() {
		$emoji.prop('hidden', true);
		$emojiToggle.attr('aria-expanded', 'false');
	}
	function insertEmoji(c) {
		var v = subjectField.value;
		var start = caretKnown ? subjectField.selectionStart : v.length;
		var end = caretKnown ? subjectField.selectionEnd : v.length;
		if (v.length - (end - start) + c.length > subjectField.maxLength) { return; }
		subjectField.value = v.slice(0, start) + c + v.slice(end);
		closeEmoji();
		subjectField.focus();
		subjectField.setSelectionRange(start + c.length, start + c.length);
		keepRecent(c);
		$subjectField.trigger('input');
	}
	$emojiToggle.on('click', function () {
		if (!$emoji.prop('hidden')) { closeEmoji(); return; }
		$emoji.prop('hidden', false);
		$emojiToggle.attr('aria-expanded', 'true');
		$emojiSearch.val('').trigger('focus');
		loadEmoji();
	});
	// Searching is not a change to the newsletter.
	$emoji.on('input change', function (e) { e.stopPropagation(); });
	$emojiSearch.on('input', showEmoji);
	$emojiSearch.on('keydown', function (e) {
		if (e.key !== 'Enter') { return; }
		e.preventDefault(); // Enter would submit the newsletter form
		if ($emojiSearch.val().trim()) { $emojiList.find('button').first().trigger('click'); }
	});
	$emojiList.on('click', 'button', function () { insertEmoji($(this).text()); });
	$(document).on('click', function (e) {
		if (!$emoji.prop('hidden') && !$(e.target).closest('.mcc-subject-row').length) { closeEmoji(); }
	});
	$(document).on('keydown', function (e) {
		if (e.key === 'Escape' && !$emoji.prop('hidden')) { closeEmoji(); $emojiToggle.trigger('focus'); }
	});

	// Template preview: a small picture next to the selector, larger in a pop-up.
	var $thumb = $('#mcc-tpl-preview .mcc-thumb');
	var $tplModal = $('#mcc-tpl-modal');
	var previews = {};
	function scaleThumb() { // the email is laid out at 640px wide and shrunk to fit the box
		var s = $thumb.width() / 640;
		$thumb.find('iframe').css({ transform: 'scale(' + s + ')', height: ($thumb.height() / s) + 'px' });
	}
	function showTemplate() {
		var id = $('#mcc_template').val();
		var $status = $thumb.find('.mcc-thumb-status');
		function show(html) {
			if (id !== $('#mcc_template').val()) { return; }
			$thumb.find('iframe').attr('srcdoc', html);
			$thumb.prop('disabled', false);
			$status.text('');
		}
		if (previews[id]) { show(previews[id]); return; }
		$thumb.prop('disabled', true).find('iframe').removeAttr('srcdoc');
		$status.text(MCC.loading);
		function failed() { if (id === $('#mcc_template').val()) { $status.text(MCC.previewError); } }
		$.post(MCC.ajaxUrl, { action: 'mcc_template_preview', _ajax_nonce: MCC.previewNonce, template: id }).done(function (res) {
			if (!res || !res.success) { failed(); return; }
			previews[id] = res.data.html;
			show(previews[id]);
		}).fail(failed);
	}
	$('#mcc_template').on('change', showTemplate);
	$(window).on('resize', scaleThumb);
	scaleThumb();
	showTemplate();
	function closeTemplate() {
		$tplModal.prop('hidden', true).find('iframe').remove();
		$thumb.trigger('focus');
	}
	$thumb.on('click', function () {
		$('#mcc-tpl-title').text($('#mcc_template option:selected').text());
		$tplModal.prop('hidden', false);
		// A new frame every time, added once the pop-up shows: Chrome leaves a reused, hidden frame blank.
		// The base keeps a click on a link in the email from replacing the preview.
		var html = previews[$('#mcc_template').val()].replace(/<head\b[^>]*>/i, '$&<base target="_blank">');
		$('<iframe sandbox="">').attr({ title: MCC.previewTitle, srcdoc: html }).insertAfter('#mcc-tpl-title');
		$tplModal.find('.mcc-modal-cancel').trigger('focus');
	});
	$tplModal.on('click', function (e) { if (e.target === this || $(e.target).is('.mcc-modal-cancel')) { closeTemplate(); } });
	$(document).on('keydown', function (e) { if (e.key === 'Escape' && !$tplModal.prop('hidden')) { closeTemplate(); } });

	// Send: ask in a pop-up first.
	var $modal = $('#mcc-modal');
	$form.find('button[name="mcc_do"][value="send"]').on('click', function (e) {
		e.preventDefault();
		if (titlesMissing() || providerMissing() || planWrong()) { return; }
		var plan = hasPlan();
		$('#mcc-modal-question').text(plan ? MCC.planTitle : MCC.sendTitle);
		$('#mcc-modal-when').text(plan ? planText() : MCC.rightAway);
		$('#mcc-modal-zone, #mcc-modal-plan-text').prop('hidden', !plan);
		$('#mcc-modal-send-text').prop('hidden', plan);
		$modal.find('.mcc-modal-send').text(plan ? MCC.planYes : MCC.sendYes);
		var provider = $provider.find('input:checked').val();
		if (provider) {
			$modal.find('tr[data-provider]').each(function () { $(this).prop('hidden', $(this).data('provider') !== provider); });
		}
		$('#mcc-modal-subject').text($('#mcc_subject').val().trim() || '—');
		$('#mcc-modal-template').text($('#mcc_template option:selected').text());
		$modal.prop('hidden', false);
		$modal.find('.mcc-modal-cancel').trigger('focus');
	});
	function closeModal() { $modal.prop('hidden', true); }
	$modal.on('click', '.mcc-modal-cancel', closeModal);
	$modal.on('click', function (e) { if (e.target === this) { closeModal(); } });
	$(document).on('keydown', function (e) { if (e.key === 'Escape' && !$modal.prop('hidden')) { closeModal(); } });
	$modal.on('click', '.mcc-modal-send', function () {
		if (window.tinymce) { window.tinymce.triggerSave(); }
		$('#mcc_confirm').val(hasPlan() ? 'plan' : 'now');
		$form.find('input[name="mcc_do"][type="hidden"]').remove();
		$form.append('<input type="hidden" name="mcc_do" value="send">');
		$(this).prop('disabled', true);
		$form[0].submit(); // native submit: skips the handler above, so the confirmation stays
	});
});
