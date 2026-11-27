/* ==========================================================================
   LMS MasterStudy — Hệ thống Chat nội bộ (#lms-chat-fab & #lms-chat-window).
   Tuân thủ Tai-lieu-phan-tich-Chat-MasterStudy.md:
   - Mọi thao tác ghi (gửi tin, upload, đánh dấu đã đọc) đi qua PHP/HTTP (CSRF).
   - WebSocket (Workerman) chỉ gửi auth + ping và nhận sự kiện realtime.
   - Tự kết nối lại với exponential backoff + jitter, đồng bộ bù qua sync?since_id.
   - Tự chuyển sang fallback polling (12s) nếu WebSocket chưa bật hoặc bị chặn.
   - Chống gửi trùng bằng client_msg_id (UUID) và khử trùng hiển thị theo msg.id.
   ========================================================================== */

(function ($) {
    'use strict';

    window.LMS = window.LMS || {};

    var EMOJIS = [
        '😊', '😄', '😂', '🥰', '🤔', '😅',
        '👍', '👏', '🙏', '🎉', '❤️', '🔥',
        '✅', '📚', '✍️', '🌟', '💯', '💡'
    ];

    var state = {
        userId: 0,
        userRole: '',
        urls: {},
        isOpen: false,
        roomsLoaded: false,
        rooms: [],
        activeRoomId: 0,
        activeRoom: null,
        roomMessages: {},      // roomId -> msg[]
        roomHasMore: {},       // roomId -> bool
        loadingOlder: false,
        seenMessageIds: {},    // msg.id -> true
        maxSeenId: 0,
        stagedFiles: [],       // File[]
        pendingRetries: {},    // clientMsgId -> { roomId, body, files }
        ws: null,
        wsConnected: false,
        pingTimer: null,
        reconnectTimer: null,
        reconnectAttempts: 0,
        fallbackTimer: null,
        searchTimer: null
    };

    function escapeHtml(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function formatBodyHtml(text) {
        var escaped = escapeHtml(text);
        return escaped.replace(/(https?:\/\/[^\s<]+)/g, function (url) {
            return '<a href="' + url + '" target="_blank" rel="noopener noreferrer">' + url + '</a>';
        });
    }

    function generateUuid() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
            var r = Math.random() * 16 | 0;
            var v = c === 'x' ? r : (r & 0x3 | 0x8);
            return v.toString(16);
        });
    }

    function formatFileSize(bytes) {
        bytes = parseInt(bytes, 10) || 0;
        if (bytes < 1024) {
            return bytes + ' B';
        }
        if (bytes < 1024 * 1024) {
            return (bytes / 1024).toFixed(1) + ' KB';
        }
        return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
    }

    function buildFileUrl(msgId, idx, download) {
        var base = state.urls.file || '';
        var sep = base.indexOf('?') === -1 ? '?' : '&';
        var url = base + sep + 'msg_id=' + encodeURIComponent(msgId) + '&idx=' + encodeURIComponent(idx);
        if (download) {
            url += '&download=1';
        }
        return url;
    }

    function normalizeMessageForMe(msg) {
        if (!msg || typeof msg !== 'object') {
            return msg;
        }
        var copy = $.extend({}, msg);
        var senderId = parseInt(copy.sender_id, 10) || 0;
        var senderRole = String(copy.sender_role || '');
        var roomType = String(copy.room_type || 'direct');

        copy.is_mine = (senderId === state.userId)
            || (roomType === 'support' && state.userRole === 'admin' && senderRole === 'admin');

        if (roomType === 'support' && senderRole === 'admin' && state.userRole !== 'admin') {
            copy.sender_name = 'Ban Giáo vụ';
        }
        return copy;
    }

    // ===================== Badges & Summary =====================

    function updateBadges(unreadRooms, unreadMessages) {
        var total = parseInt(unreadMessages, 10);
        if (isNaN(total)) {
            total = parseInt(unreadRooms, 10) || 0;
        }
        var roomsCount = parseInt(unreadRooms, 10) || 0;

        var $fabBadge = $('#lms-chat-fab-badge');
        if (total <= 0) {
            $fabBadge.attr('hidden', 'hidden').text('0');
        } else {
            $fabBadge.removeAttr('hidden').text(total > 99 ? '99+' : total);
        }

        $('#lms-chat-header-count').text(roomsCount > 0 ? roomsCount : total);
    }

    function fetchUnreadSummary() {
        if (!state.urls.unread) {
            return;
        }
        LMS.ajax(state.urls.unread, { method: 'GET', cache: false })
            .done(function (res) {
                if (res && res.ok) {
                    updateBadges(res.unread_rooms, res.unread_messages);
                }
            });
    }

    // ===================== Render Rooms (Cột trái) =====================

    function renderRoomList() {
        var $list = $('#lms-chat-room-list');
        if (!state.rooms || !state.rooms.length) {
            $list.html('<div class="lms-chat-empty-rooms">Không tìm thấy cuộc hội thoại nào.</div>');
            return;
        }

        var html = '';
        for (var i = 0; i < state.rooms.length; i++) {
            var r = state.rooms[i];
            var isActive = (parseInt(r.id, 10) === state.activeRoomId);
            var unread = parseInt(r.unread_count, 10) || 0;
            var cls = 'lms-chat-room-item'
                + (isActive ? ' active' : '')
                + (unread > 0 ? ' has-unread' : '');
            var avatarCls = 'lms-chat-room-avatar' + (r.room_type === 'support' && state.userRole !== 'admin' ? ' is-support' : '');
            var avatarInner = '';

            if (r.room_type === 'support' && state.userRole !== 'admin') {
                avatarInner = '<i class="fa-solid fa-headset"></i>';
            } else if (r.avatar_url) {
                avatarInner = '<img src="' + escapeHtml(r.avatar_url) + '" alt="' + escapeHtml(r.title) + '">';
            } else {
                avatarInner = escapeHtml(r.avatar_text || 'U');
            }

            html += '<div class="' + cls + '" role="option" data-room-id="' + parseInt(r.id, 10) + '">'
                + '<div class="' + avatarCls + '">' + avatarInner + '</div>'
                + '<div class="lms-chat-room-meta">'
                + '  <div class="lms-chat-room-top">'
                + '    <span class="lms-chat-room-name" title="' + escapeHtml(r.title) + '">' + escapeHtml(r.title) + '</span>'
                + '    <span class="lms-chat-room-time">' + escapeHtml(r.time_label || '') + '</span>'
                + '  </div>'
                + '  <div class="lms-chat-room-bottom">'
                + '    <span class="lms-chat-room-snippet">' + escapeHtml(r.snippet || '') + '</span>'
                + (unread > 0
                    ? '<span class="lms-chat-room-badge">' + (unread > 99 ? '99+' : unread) + '</span>'
                    : '')
                + '  </div>'
                + '</div>'
                + '</div>';
        }

        $list.html(html);
    }

    function loadRooms(callback) {
        if (!state.urls.rooms) {
            return;
        }
        var q = $.trim($('#lms-chat-search').val() || '');
        var filter = $('#lms-chat-filter').val() || 'all';

        LMS.ajax(state.urls.rooms, {
            method: 'GET',
            cache: false,
            data: { q: q, filter: filter }
        }).done(function (res) {
            if (!res || !res.ok) {
                return;
            }
            state.rooms = res.rooms || [];
            state.roomsLoaded = true;
            for (var i = 0; i < state.rooms.length; i++) {
                var lastId = parseInt(state.rooms[i].last_message_id, 10) || 0;
                if (lastId > state.maxSeenId) {
                    state.maxSeenId = lastId;
                }
            }
            updateBadges(res.unread_rooms, res.unread_messages);
            renderRoomList();
            if (typeof callback === 'function') {
                callback(state.rooms);
            }
        }).fail(function () {
            $('#lms-chat-room-list').html('<div class="lms-chat-empty-rooms">Không tải được danh sách.</div>');
        });
    }

    // ===================== Render Messages (Cột phải) =====================

    function buildMessageBubbleHtml(msg, extraStatusHtml) {
        var isMine = !!msg.is_mine;
        var rowCls = 'lms-chat-msg-row ' + (isMine ? 'is-mine' : 'is-theirs');
        var msgIdAttr = msg.id ? ' data-msg-id="' + parseInt(msg.id, 10) + '"' : '';
        var clientAttr = msg.client_msg_id ? ' data-client-msg-id="' + escapeHtml(msg.client_msg_id) + '"' : '';

        var bodyHtml = '';
        if (msg.body && String(msg.body).trim() !== '') {
            bodyHtml = '<div class="lms-chat-msg-text">' + formatBodyHtml(msg.body) + '</div>';
        }

        var attHtml = '';
        if (msg.attachments && msg.attachments.length) {
            attHtml = '<div class="lms-chat-att-list">';
            for (var i = 0; i < msg.attachments.length; i++) {
                var att = msg.attachments[i];
                var idx = typeof att.index !== 'undefined' ? att.index : i;
                if (msg.id) {
                    if (att.is_image) {
                        var viewUrl = buildFileUrl(msg.id, idx, false);
                        attHtml += '<a href="' + escapeHtml(viewUrl) + '" target="_blank" rel="noopener noreferrer" class="lms-chat-att-img-link">'
                            + '<img src="' + escapeHtml(viewUrl) + '" alt="' + escapeHtml(att.name || 'image') + '" loading="lazy">'
                            + '</a>';
                    } else {
                        var dlUrl = buildFileUrl(msg.id, idx, true);
                        attHtml += '<a href="' + escapeHtml(dlUrl) + '" class="lms-chat-att-file" target="_blank" rel="noopener noreferrer">'
                            + '<i class="fa-regular fa-file-lines"></i>'
                            + '<span class="lms-chat-att-file-name" title="' + escapeHtml(att.name) + '">' + escapeHtml(att.name) + '</span>'
                            + '<small class="text-muted">' + escapeHtml(formatFileSize(att.size)) + '</small>'
                            + '</a>';
                    }
                } else {
                    attHtml += '<div class="lms-chat-att-file">'
                        + '<i class="fa-solid fa-spinner fa-spin"></i>'
                        + '<span class="lms-chat-att-file-name">' + escapeHtml(att.name || 'Đang tải tệp...') + '</span>'
                        + '</div>';
                }
            }
            attHtml += '</div>';
        }

        var timeHtml = extraStatusHtml || escapeHtml(msg.time_label || '');

        return '<div class="' + rowCls + '"' + msgIdAttr + clientAttr + ' data-date-key="' + escapeHtml(msg.date_key || '') + '">'
            + '<div class="lms-chat-bubble">'
            + bodyHtml
            + attHtml
            + '<div class="lms-chat-msg-time">' + timeHtml + '</div>'
            + '</div>'
            + '</div>';
    }

    function renderActiveRoomMessages(scrollToBottom) {
        var $box = $('#lms-chat-messages');
        var msgs = state.roomMessages[state.activeRoomId] || [];

        if (!state.activeRoomId) {
            $box.html(
                '<div class="lms-chat-placeholder">'
                + '<i class="fa-regular fa-comments"></i>'
                + '<p>Chọn một cuộc hội thoại ở bên trái để bắt đầu nhắn tin</p>'
                + '</div>'
            );
            return;
        }

        if (!msgs.length) {
            $box.html(
                '<div class="lms-chat-placeholder">'
                + '<i class="fa-regular fa-paper-plane"></i>'
                + '<p>Chưa có tin nhắn nào. Hãy gửi lời chào đầu tiên!</p>'
                + '</div>'
            );
            return;
        }

        var html = '';
        var lastDateKey = '';
        for (var i = 0; i < msgs.length; i++) {
            var m = msgs[i];
            if (m.date_key && m.date_key !== lastDateKey) {
                lastDateKey = m.date_key;
                html += '<div class="lms-chat-date-sep" data-sep-date="' + escapeHtml(m.date_key) + '">'
                    + escapeHtml(m.date_label || m.date_key)
                    + '</div>';
            }
            html += buildMessageBubbleHtml(m);
        }

        $box.html(html);
        if (scrollToBottom) {
            $box.scrollTop($box[0].scrollHeight);
        }
    }

    function setComposerEnabled(enabled) {
        $('#lms-chat-input, #lms-chat-emoji-btn, #lms-chat-img-btn, #lms-chat-file-btn, #lms-chat-send-btn')
            .prop('disabled', !enabled);
    }

    function selectRoom(roomId, focusInput) {
        roomId = parseInt(roomId, 10) || 0;
        if (roomId <= 0 || !state.urls.messages) {
            return;
        }

        state.activeRoomId = roomId;
        $('#lms-chat-window').addClass('is-mobile-conv-open');
        setComposerEnabled(true);
        renderRoomList();

        // Cập nhật tiêu đề tạm từ danh sách phòng nếu có
        for (var i = 0; i < state.rooms.length; i++) {
            if (parseInt(state.rooms[i].id, 10) === roomId) {
                $('#lms-chat-peer-title').text(state.rooms[i].title || '');
                $('#lms-chat-peer-subtitle').text(state.rooms[i].subtitle || '');
                break;
            }
        }

        LMS.ajax(state.urls.messages, {
            method: 'GET',
            cache: false,
            data: { room_id: roomId, before_id: 0 }
        }).done(function (res) {
            if (!res || !res.ok) {
                return;
            }
            if (res.room) {
                state.activeRoom = res.room;
                $('#lms-chat-peer-title').text(res.room.title || '');
                $('#lms-chat-peer-subtitle').text(res.room.subtitle || '');
            }

            var list = [];
            var raw = res.messages || [];
            for (var j = 0; j < raw.length; j++) {
                var norm = normalizeMessageForMe(raw[j]);
                var mid = parseInt(norm.id, 10) || 0;
                if (mid > 0) {
                    state.seenMessageIds[mid] = true;
                    if (mid > state.maxSeenId) {
                        state.maxSeenId = mid;
                    }
                }
                list.push(norm);
            }
            state.roomMessages[roomId] = list;
            state.roomHasMore[roomId] = !!res.has_more;

            renderActiveRoomMessages(true);
            markRoomAsRead(roomId);

            if (focusInput) {
                $('#lms-chat-input').trigger('focus');
            }
        });
    }

    function loadOlderMessages() {
        var roomId = state.activeRoomId;
        if (!roomId || state.loadingOlder || !state.roomHasMore[roomId]) {
            return;
        }
        var current = state.roomMessages[roomId] || [];
        if (!current.length) {
            return;
        }
        var oldestId = parseInt(current[0].id, 10) || 0;
        if (oldestId <= 1) {
            state.roomHasMore[roomId] = false;
            return;
        }

        state.loadingOlder = true;
        var $box = $('#lms-chat-messages');
        var prevHeight = $box[0].scrollHeight;

        LMS.ajax(state.urls.messages, {
            method: 'GET',
            cache: false,
            data: { room_id: roomId, before_id: oldestId }
        }).done(function (res) {
            if (!res || !res.ok) {
                return;
            }
            var raw = res.messages || [];
            state.roomHasMore[roomId] = !!res.has_more;
            if (!raw.length) {
                return;
            }
            var older = [];
            for (var i = 0; i < raw.length; i++) {
                var norm = normalizeMessageForMe(raw[i]);
                var mid = parseInt(norm.id, 10) || 0;
                if (mid > 0 && !state.seenMessageIds[mid]) {
                    state.seenMessageIds[mid] = true;
                    older.push(norm);
                }
            }
            state.roomMessages[roomId] = older.concat(state.roomMessages[roomId] || []);
            renderActiveRoomMessages(false);
            var newHeight = $box[0].scrollHeight;
            $box.scrollTop(newHeight - prevHeight);
        }).always(function () {
            state.loadingOlder = false;
        });
    }

    function markRoomAsRead(roomId) {
        roomId = parseInt(roomId, 10) || 0;
        if (roomId <= 0 || !state.urls.read) {
            return;
        }
        for (var i = 0; i < state.rooms.length; i++) {
            if (parseInt(state.rooms[i].id, 10) === roomId) {
                state.rooms[i].unread_count = 0;
            }
        }
        renderRoomList();

        LMS.post(state.urls.read, { room_id: roomId })
            .done(function (res) {
                if (res && res.ok) {
                    updateBadges(res.unread_rooms, res.unread_messages);
                }
            });
    }

    // ===================== Nhận tin nhắn mới (Mục 8.2 #3) =====================

    LMS.chat = LMS.chat || {};

    /**
     * Điểm hội tụ duy nhất cho mọi tin nhắn đến (từ WebSocket, sync, hoặc response gửi tin).
     */
    LMS.chat.appendIncoming = function (rawMsg) {
        if (!rawMsg || !rawMsg.id) {
            return;
        }
        var msg = normalizeMessageForMe(rawMsg);
        var msgId = parseInt(msg.id, 10) || 0;
        var roomId = parseInt(msg.room_id, 10) || 0;
        if (msgId <= 0 || roomId <= 0) {
            return;
        }

        if (msgId > state.maxSeenId) {
            state.maxSeenId = msgId;
        }

        // Nếu có bong bóng tạm (optimistic UI) trùng client_msg_id -> thay thế bằng tin thật
        if (msg.client_msg_id) {
            var $temp = $('#lms-chat-messages [data-client-msg-id="' + escapeHtml(msg.client_msg_id) + '"]');
            if ($temp.length) {
                $temp.replaceWith(buildMessageBubbleHtml(msg));
                delete state.pendingRetries[msg.client_msg_id];
            }
        }

        // Khử trùng theo msg.id
        if (state.seenMessageIds[msgId]) {
            return;
        }
        state.seenMessageIds[msgId] = true;

        if (!state.roomMessages[roomId]) {
            state.roomMessages[roomId] = [];
        }
        state.roomMessages[roomId].push(msg);

        var isViewingThisRoom = state.isOpen && (state.activeRoomId === roomId) && !document.hidden;

        if (state.activeRoomId === roomId) {
            var $box = $('#lms-chat-messages');
            $box.find('.lms-chat-placeholder').remove();
            if (msg.date_key && !$box.find('[data-sep-date="' + escapeHtml(msg.date_key) + '"]').length) {
                $box.append(
                    '<div class="lms-chat-date-sep" data-sep-date="' + escapeHtml(msg.date_key) + '">'
                    + escapeHtml(msg.date_label || msg.date_key)
                    + '</div>'
                );
            }
            if (!$box.find('[data-msg-id="' + msgId + '"]').length) {
                $box.append(buildMessageBubbleHtml(msg));
            }
            $box.scrollTop($box[0].scrollHeight);
        }

        // Cập nhật dòng hội thoại ở cột trái
        var foundRoom = false;
        for (var i = 0; i < state.rooms.length; i++) {
            if (parseInt(state.rooms[i].id, 10) === roomId) {
                foundRoom = true;
                var r = state.rooms[i];
                if (msg.message_type === 'image') {
                    r.snippet = msg.body ? '[Hình ảnh] ' + msg.body : '[Hình ảnh]';
                } else if (msg.message_type === 'file') {
                    r.snippet = msg.body ? '[Tệp đính kèm] ' + msg.body : '[Tệp đính kèm]';
                } else {
                    r.snippet = msg.body || '';
                }
                r.time_label = msg.time_label || '';
                r.last_message_id = msgId;
                if (!msg.is_mine && !isViewingThisRoom) {
                    r.unread_count = (parseInt(r.unread_count, 10) || 0) + 1;
                }
                // Đưa phòng vừa có tin nhắn mới lên đầu danh sách
                state.rooms.splice(i, 1);
                state.rooms.unshift(r);
                break;
            }
        }

        if (!foundRoom && state.isOpen) {
            loadRooms();
        } else if (state.roomsLoaded) {
            renderRoomList();
        }

        if (isViewingThisRoom && !msg.is_mine) {
            markRoomAsRead(roomId);
        } else if (!msg.is_mine) {
            fetchUnreadSummary();
        }
    };

    // ===================== Gửi tin nhắn & Đính kèm (Mục 8.2 #2) =====================

    function renderStagedFiles() {
        var $preview = $('#lms-chat-file-preview');
        if (!state.stagedFiles.length) {
            $preview.attr('hidden', 'hidden').empty();
            return;
        }
        var html = '';
        for (var i = 0; i < state.stagedFiles.length; i++) {
            var f = state.stagedFiles[i];
            html += '<div class="lms-chat-staged-chip">'
                + '<span title="' + escapeHtml(f.name) + '">' + escapeHtml(f.name) + '</span>'
                + '<button type="button" class="lms-chat-staged-remove" data-idx="' + i + '" aria-label="Xoá tệp">&times;</button>'
                + '</div>';
        }
        $preview.removeAttr('hidden').html(html);
    }

    function addStagedFiles(fileList) {
        if (!fileList || !fileList.length) {
            return;
        }
        for (var i = 0; i < fileList.length; i++) {
            var f = fileList[i];
            if (state.stagedFiles.length >= 4) {
                LMS.toast('warning', 'Chỉ được đính kèm tối đa 4 tệp mỗi lần gửi.');
                break;
            }
            if (f.size > 10 * 1024 * 1024) {
                LMS.toast('error', 'Tệp "' + f.name + '" vượt quá giới hạn 10MB.');
                continue;
            }
            state.stagedFiles.push(f);
        }
        renderStagedFiles();
    }

    function transmitMessage(roomId, body, files, clientMsgId) {
        var $box = $('#lms-chat-messages');
        $box.find('.lms-chat-placeholder').remove();

        var tempAttachments = [];
        for (var i = 0; i < files.length; i++) {
            tempAttachments.push({ name: files[i].name, size: files[i].size });
        }

        var tempMsg = {
            id: 0,
            room_id: roomId,
            is_mine: true,
            client_msg_id: clientMsgId,
            body: body,
            attachments: tempAttachments
        };

        var $existingTemp = $box.find('[data-client-msg-id="' + escapeHtml(clientMsgId) + '"]');
        var sendingHtml = buildMessageBubbleHtml(tempMsg, '<i class="fa-solid fa-spinner fa-spin"></i> Đang gửi...');
        if ($existingTemp.length) {
            $existingTemp.replaceWith(sendingHtml);
        } else {
            $box.append(sendingHtml);
            $box.scrollTop($box[0].scrollHeight);
        }

        var fd = new FormData();
        fd.append('csrf_token', LMS.csrfToken());
        fd.append('room_id', roomId);
        fd.append('body', body);
        fd.append('client_msg_id', clientMsgId);
        for (var j = 0; j < files.length; j++) {
            fd.append('files[]', files[j]);
        }

        LMS.ajax(state.urls.send, {
            method: 'POST',
            data: fd,
            processData: false,
            contentType: false
        }).done(function (res) {
            if (res && res.ok && res.message) {
                LMS.chat.appendIncoming(res.message);
            } else {
                var errText = (res && res.error) ? res.error : 'Không gửi được tin nhắn.';
                LMS.toast('error', errText);
                $box.find('[data-client-msg-id="' + escapeHtml(clientMsgId) + '"]').remove();
            }
        }).fail(function (xhr) {
            var json = xhr && xhr.responseJSON ? xhr.responseJSON : null;
            if (json && json.error && xhr.status >= 400 && xhr.status < 500) {
                LMS.toast('error', json.error);
                $box.find('[data-client-msg-id="' + escapeHtml(clientMsgId) + '"]').remove();
                return;
            }
            // Lỗi mạng -> giữ lại client_msg_id để bấm "Gửi lại" không bị trùng
            state.pendingRetries[clientMsgId] = {
                roomId: roomId,
                body: body,
                files: files
            };
            var retryHtml = '<span class="text-danger">Lỗi mạng.</span> '
                + '<button type="button" class="lms-chat-retry-btn" data-retry-id="' + escapeHtml(clientMsgId) + '">Gửi lại</button>';
            var $failedRow = $box.find('[data-client-msg-id="' + escapeHtml(clientMsgId) + '"]');
            $failedRow.find('.lms-chat-msg-time').html(retryHtml);
        });
    }

    function handleComposerSubmit(e) {
        if (e) {
            e.preventDefault();
        }
        var roomId = state.activeRoomId;
        if (!roomId) {
            return;
        }
        var $input = $('#lms-chat-input');
        var body = $.trim($input.val() || '');
        var files = state.stagedFiles.slice(0);

        if (body === '' && !files.length) {
            return;
        }

        var clientMsgId = generateUuid();
        $input.val('');
        state.stagedFiles = [];
        renderStagedFiles();

        transmitMessage(roomId, body, files, clientMsgId);
    }

    // ===================== Sync & WebSocket & Fallback (Mục 7 & 8.2) =====================

    function syncDelta() {
        if (!state.urls.sync) {
            return;
        }
        LMS.ajax(state.urls.sync, {
            method: 'GET',
            cache: false,
            data: { since_id: state.maxSeenId }
        }).done(function (res) {
            if (!res || !res.ok) {
                return;
            }
            updateBadges(res.unread_rooms, res.unread_messages);
            var list = res.messages || [];
            for (var i = 0; i < list.length; i++) {
                LMS.chat.appendIncoming(list[i]);
            }
        });
    }

    function startFallbackPolling() {
        if (state.fallbackTimer) {
            return;
        }
        state.fallbackTimer = window.setInterval(function () {
            if (document.hidden || state.wsConnected) {
                return;
            }
            if (state.maxSeenId > 0 || state.isOpen) {
                syncDelta();
            } else {
                fetchUnreadSummary();
            }
        }, 12000);
    }

    function stopFallbackPolling() {
        if (state.fallbackTimer) {
            window.clearInterval(state.fallbackTimer);
            state.fallbackTimer = null;
        }
    }

    function scheduleReconnect() {
        if (state.reconnectTimer) {
            return;
        }
        startFallbackPolling();
        var exp = Math.min(30000, 1000 * Math.pow(2, state.reconnectAttempts));
        var jitter = Math.floor(Math.random() * 600);
        state.reconnectAttempts++;

        state.reconnectTimer = window.setTimeout(function () {
            state.reconnectTimer = null;
            connectWebSocket();
        }, exp + jitter);
    }

    function clearPingTimer() {
        if (state.pingTimer) {
            window.clearInterval(state.pingTimer);
            state.pingTimer = null;
        }
    }

    function connectWebSocket() {
        if (!state.urls.wsToken || typeof window.WebSocket === 'undefined') {
            startFallbackPolling();
            return;
        }
        if (state.ws && (state.ws.readyState === WebSocket.OPEN || state.ws.readyState === WebSocket.CONNECTING)) {
            return;
        }

        LMS.ajax(state.urls.wsToken, { method: 'GET', cache: false })
            .done(function (res) {
                if (!res || !res.ok || !res.enabled || !res.ws_url || !res.token) {
                    startFallbackPolling();
                    return;
                }

                var ws;
                try {
                    ws = new WebSocket(res.ws_url);
                } catch (err) {
                    scheduleReconnect();
                    return;
                }
                state.ws = ws;

                ws.onopen = function () {
                    ws.send(JSON.stringify({ t: 'auth', token: res.token }));
                };

                ws.onmessage = function (ev) {
                    var data;
                    try {
                        data = JSON.parse(ev.data);
                    } catch (e) {
                        return;
                    }
                    if (!data || !data.t) {
                        return;
                    }

                    if (data.t === 'auth_ok') {
                        state.wsConnected = true;
                        state.reconnectAttempts = 0;
                        stopFallbackPolling();
                        clearPingTimer();
                        state.pingTimer = window.setInterval(function () {
                            if (state.ws && state.ws.readyState === WebSocket.OPEN) {
                                state.ws.send('{"t":"ping"}');
                            }
                        }, 25000);
                        // Lấy bù tin nhắn bị lỡ trong lúc kết nối lại
                        syncDelta();
                        return;
                    }

                    if (data.t === 'message' && data.message) {
                        LMS.chat.appendIncoming(data.message);
                        return;
                    }

                    if (data.t === 'read') {
                        updateBadges(data.unread_rooms, data.unread_messages);
                        var rId = parseInt(data.room_id, 10) || 0;
                        if (rId > 0) {
                            for (var i = 0; i < state.rooms.length; i++) {
                                if (parseInt(state.rooms[i].id, 10) === rId) {
                                    state.rooms[i].unread_count = 0;
                                }
                            }
                            if (state.roomsLoaded) {
                                renderRoomList();
                            }
                        }
                    }
                };

                ws.onclose = function () {
                    state.wsConnected = false;
                    clearPingTimer();
                    scheduleReconnect();
                };

                ws.onerror = function (err) {
                    try {
                        ws.close();
                    } catch (e) {
                        console.warn('[LMS chat] WebSocket close cleanup failed:', e);
                    }
                };
            })
            .fail(function () {
                scheduleReconnect();
            });
    }

    // ===================== Mở cửa sổ & Điểm chạm Nghiệp vụ (Mục 8.1) =====================

    function openChatWindow(autoSelectFirst) {
        var $win = $('#lms-chat-window');
        if (!$win.length) {
            return;
        }
        $win.removeAttr('hidden');
        state.isOpen = true;

        if (!state.roomsLoaded) {
            loadRooms(function (rooms) {
                if (autoSelectFirst && !state.activeRoomId && rooms.length && window.innerWidth >= 768) {
                    selectRoom(rooms[0].id, false);
                }
            });
        } else if (state.activeRoomId) {
            markRoomAsRead(state.activeRoomId);
        }
    }

    function closeChatWindow() {
        $('#lms-chat-window').attr('hidden', 'hidden');
        $('#lms-chat-emoji-popover').attr('hidden', 'hidden');
        state.isOpen = false;
    }

    /**
     * Mở trực tiếp hội thoại với 1 user_id cụ thể (VD: nút chat ở bảng học viên của Giáo viên).
     */
    LMS.chat.openWith = function (targetUserId) {
        targetUserId = parseInt(targetUserId, 10) || 0;
        if (targetUserId <= 0 || !state.urls.open) {
            return;
        }
        openChatWindow(false);

        LMS.post(state.urls.open, { target_user_id: targetUserId })
            .done(function (res) {
                if (res && res.ok && res.room_id) {
                    loadRooms(function () {
                        selectRoom(res.room_id, true);
                    });
                } else {
                    LMS.toast('error', (res && res.error) ? res.error : 'Bạn không thể nhắn tin cho người này.');
                }
            })
            .fail(function (xhr) {
                var msg = (xhr && xhr.responseJSON && xhr.responseJSON.error)
                    ? xhr.responseJSON.error
                    : 'Bạn không thể nhắn tin cho người này.';
                LMS.toast('error', msg);
            });
    };

    // Bí danh tương thích
    LMS.chat.openWithUser = LMS.chat.openWith;
    LMS.chat.appendIncomingMessages = function (messages) {
        if ($.isArray(messages)) {
            for (var i = 0; i < messages.length; i++) {
                LMS.chat.appendIncoming(messages[i]);
            }
        }
    };

    // ===================== Khởi tạo =====================

    function initEmojiPopover() {
        var html = '';
        for (var i = 0; i < EMOJIS.length; i++) {
            html += '<button type="button" class="lms-chat-emoji-item" data-emoji="' + EMOJIS[i] + '">' + EMOJIS[i] + '</button>';
        }
        $('#lms-chat-emoji-popover').html(html);
    }

    $(function () {
        var $win = $('#lms-chat-window');
        if (!$win.length) {
            return;
        }

        state.userId = parseInt($win.attr('data-user-id'), 10) || 0;
        state.userRole = String($win.attr('data-user-role') || '');
        if (state.userId <= 0) {
            return;
        }

        state.urls = {
            wsToken:  $win.attr('data-ws-token-url'),
            unread:   $win.attr('data-unread-url'),
            rooms:    $win.attr('data-rooms-url'),
            messages: $win.attr('data-messages-url'),
            sync:     $win.attr('data-sync-url'),
            open:     $win.attr('data-open-url'),
            send:     $win.attr('data-send-url'),
            read:     $win.attr('data-read-url'),
            file:     $win.attr('data-file-url')
        };

        initEmojiPopover();
        fetchUnreadSummary();
        connectWebSocket();

        // Nút nổi #lms-chat-fab
        $('#lms-chat-fab').on('click', function (e) {
            e.preventDefault();
            if (state.isOpen) {
                closeChatWindow();
            } else {
                openChatWindow(true);
            }
        });

        // Thu nhỏ cửa sổ
        $('#lms-chat-minimize').on('click', function (e) {
            e.preventDefault();
            closeChatWindow();
        });

        // Thu gọn / mở rộng cột trái
        $('#lms-chat-toggle-sidebar').on('click', function (e) {
            e.preventDefault();
            $win.toggleClass('is-sidebar-collapsed');
        });

        // Nút quay lại danh sách trên mobile
        $('#lms-chat-back-btn').on('click', function (e) {
            e.preventDefault();
            $win.removeClass('is-mobile-conv-open');
        });

        // Chọn hội thoại ở cột trái
        $('#lms-chat-room-list').on('click', '.lms-chat-room-item', function () {
            var roomId = parseInt($(this).attr('data-room-id'), 10) || 0;
            if (roomId > 0) {
                selectRoom(roomId, true);
            }
        });

        // Tìm kiếm & lọc hội thoại
        $('#lms-chat-search').on('input', function () {
            if (state.searchTimer) {
                window.clearTimeout(state.searchTimer);
            }
            state.searchTimer = window.setTimeout(function () {
                loadRooms();
            }, 250);
        });

        $('#lms-chat-filter').on('change', function () {
            loadRooms();
        });

        // Cuộn lên để tải lịch sử tin nhắn cũ
        $('#lms-chat-messages').on('scroll', function () {
            if (this.scrollTop < 40) {
                loadOlderMessages();
            }
        });

        // Gửi tin nhắn bằng phím Enter (Shift+Enter xuống dòng)
        $('#lms-chat-input').on('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                handleComposerSubmit(e);
            }
        });

        $('#lms-chat-composer').on('submit', handleComposerSubmit);

        // Chọn Emoji
        $('#lms-chat-emoji-btn').on('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            var $pop = $('#lms-chat-emoji-popover');
            if ($pop.attr('hidden')) {
                $pop.removeAttr('hidden');
            } else {
                $pop.attr('hidden', 'hidden');
            }
        });

        $('#lms-chat-emoji-popover').on('click', '.lms-chat-emoji-item', function (e) {
            e.preventDefault();
            var emoji = $(this).attr('data-emoji') || '';
            var $input = $('#lms-chat-input');
            $input.val(($input.val() || '') + emoji).trigger('focus');
            $('#lms-chat-emoji-popover').attr('hidden', 'hidden');
        });

        $(document).on('click', function (e) {
            if (!$(e.target).closest('.lms-chat-emoji-wrap').length) {
                $('#lms-chat-emoji-popover').attr('hidden', 'hidden');
            }
        });

        // Đính kèm hình ảnh & tài liệu
        $('#lms-chat-img-btn').on('click', function () {
            $('#lms-chat-img-input').trigger('click');
        });
        $('#lms-chat-file-btn').on('click', function () {
            $('#lms-chat-file-input').trigger('click');
        });

        $('#lms-chat-img-input, #lms-chat-file-input').on('change', function () {
            addStagedFiles(this.files);
            this.value = '';
        });

        $('#lms-chat-file-preview').on('click', '.lms-chat-staged-remove', function () {
            var idx = parseInt($(this).attr('data-idx'), 10);
            if (!isNaN(idx)) {
                state.stagedFiles.splice(idx, 1);
                renderStagedFiles();
            }
        });

        // Bấm "Gửi lại" khi tin nhắn bị lỗi mạng
        $('#lms-chat-messages').on('click', '.lms-chat-retry-btn', function () {
            var clientMsgId = $(this).attr('data-retry-id');
            var pending = state.pendingRetries[clientMsgId];
            if (pending) {
                transmitMessage(pending.roomId, pending.body, pending.files, clientMsgId);
            }
        });

        // Điểm chạm toàn cục: [data-lms-chat-user="<user_id>"]
        $(document).on('click', '[data-lms-chat-user]', function (e) {
            e.preventDefault();
            e.stopPropagation();
            var targetId = parseInt($(this).attr('data-lms-chat-user'), 10) || 0;
            if (targetId > 0) {
                LMS.chat.openWith(targetId);
            }
        });
    });
})(jQuery);
