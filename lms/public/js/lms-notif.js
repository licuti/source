/* ==========================================================================
   LMS — Chuông thông báo (T10).
   - Mở dropdown → load danh sách, tự động đánh dấu đã xem/đã đọc và xoá badge
   - Click "Đánh dấu tất cả đã đọc" → POST (CSRF kèm theo LMS.post)
   - Click 1 thông báo → đánh dấu đã đọc rồi mở link (nếu có)
   Endpoint: module ẩn lms-thong-bao (router đảm nhiệm auth gate + CSRF + quyền).
   ========================================================================== */

(function ($) {
    'use strict';

    window.LMS = window.LMS || {};

    LMS.notif = {
        urls: {
            list: null,
            markRead: null,
            markAllRead: null
        },
        loaded: false
    };

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function updateBadge(count) {
        var $badge = $('#lms-notif-count');
        count = parseInt(count, 10) || 0;
        if (count <= 0) {
            $badge.attr('hidden', 'hidden').text('0');
        } else {
            $badge.removeAttr('hidden').text(count > 99 ? '99+' : count);
        }
    }

    function renderEmpty() {
        $('#lms-notif-list').html(
            '<div class="lms-dd-empty">'
            + '<i class="fa-solid fa-bell-slash d-block mb-2" style="font-size:1.4rem;"></i>'
            + 'Không có thông báo mới.'
            + '</div>'
        );
    }

    function renderItems(items) {
        if (!items || !items.length) {
            renderEmpty();
            return;
        }
        var html = '';
        $.each(items, function (i, it) {
            var unreadCls = it.is_read ? '' : ' lms-unread';
            html += '<a href="#" class="lms-dd-item' + unreadCls + '" data-notif-id="' + it.id + '"'
                + ' data-link="' + escapeHtml(it.link_url || '') + '">'
                + '<div class="lms-dd-title">' + escapeHtml(it.title) + '</div>'
                + '<div class="lms-dd-msg">' + escapeHtml(it.message) + '</div>'
                + '<div class="lms-dd-time">' + escapeHtml(it.created_at) + '</div>'
                + '</a>';
        });
        $('#lms-notif-list').html(html);
    }

    function loadList(markSeenOnOpen) {
        if (!LMS.notif.urls.list) {
            return;
        }
        // Giữ lại nội dung cũ nếu có, chỉ hiện loading khi danh sách trống
        if (!$('#lms-notif-list .lms-dd-item').length) {
            $('#lms-notif-list').html('<div class="lms-dd-empty">Đang tải thông báo...</div>');
        }

        LMS.ajax(LMS.notif.urls.list, { method: 'GET', cache: false })
            .done(function (res) {
                if (res && res.ok) {
                    renderItems(res.items);
                    LMS.notif.loaded = true;

                    if (markSeenOnOpen) {
                        // Tự động xoá badge và đồng bộ đã đọc về database
                        updateBadge(0);
                        if (res.unread > 0 && LMS.notif.urls.markAllRead) {
                            LMS.post(LMS.notif.urls.markAllRead, {})
                                .done(function () {
                                    updateBadge(0);
                                });
                        }
                    } else {
                        updateBadge(res.unread);
                    }
                }
            })
            .fail(function () {
                if (!$('#lms-notif-list .lms-dd-item').length) {
                    $('#lms-notif-list').html('<div class="lms-dd-empty">Không tải được thông báo.</div>');
                }
            });
    }

    function markRead(notifId, link) {
        return LMS.post(LMS.notif.urls.markRead, { id: notifId })
            .done(function (res) {
                if (res && res.ok) {
                    updateBadge(res.unread);
                }
            })
            .always(function () {
                if (link && link !== '#' && link !== 'javascript:;') {
                    window.location.href = link;
                }
            });
    }

    function onDropdownOpen() {
        // Xoá badge số đếm ngay khi mở chuông
        updateBadge(0);
        // Tải danh sách và tự động đánh dấu đã đọc
        loadList(true);
    }

    $(function () {
        // URL endpoint từ layout
        var $list = $('#lms-notif-list');
        LMS.notif.urls.list = $list.data('list-url');
        LMS.notif.urls.markRead = $list.data('mark-read-url');
        LMS.notif.urls.markAllRead = $list.data('mark-all-read-url') || $('.lms-mark-all-read').data('url');

        var openDebounce = null;
        function triggerOpen() {
            if (openDebounce) {
                clearTimeout(openDebounce);
            }
            openDebounce = setTimeout(function () {
                onDropdownOpen();
            }, 10);
        }

        // Mở dropdown qua custom event lms:dropdown:opened
        $(document).on('lms:dropdown:opened', function (e) {
            if ($(e.target).find('#lms-notif-btn').length || $(e.target).attr('id') === 'lms-notif-btn') {
                triggerOpen();
            }
        });

        // Mở dropdown qua click nút chuông
        $(document).on('click', '#lms-notif-btn', function () {
            setTimeout(function () {
                var $dd = $('#lms-notif-btn').closest('.lms-dropdown');
                if ($dd.hasClass('open')) {
                    triggerOpen();
                }
            }, 15);
        });

        // Đánh dấu tất cả đã đọc (nút bấm tay)
        $(document).on('click', '.lms-mark-all-read', function (e) {
            e.preventDefault();
            var url = $(this).data('url') || LMS.notif.urls.markAllRead;
            if (!url) {
                return;
            }
            LMS.post(url, {})
                .done(function (res) {
                    if (res && res.ok) {
                        updateBadge(0);
                        $('.lms-dd-item.lms-unread').removeClass('lms-unread');
                        $('.lms-unread-row').removeClass('lms-unread-row').css('background', '');
                        $('.lms-badge-primary').remove();
                        $('.lms-alert-banner').fadeOut();
                        LMS.toast('success', 'Đã đánh dấu tất cả thông báo là đã đọc.');
                    }
                })
                .fail(function () {
                    LMS.toast('error', 'Không thể đánh dấu thông báo. Vui lòng thử lại.');
                });
        });

        // Click 1 thông báo trong dropdown → đánh dấu đã đọc + mở link
        $(document).on('click', '.lms-dd-item[data-notif-id]', function (e) {
            e.preventDefault();
            var $item = $(this);
            var link = $item.data('link');
            var notifId = $item.data('notif-id');
            $item.removeClass('lms-unread');
            markRead(notifId, link);
        });

        // Click 1 thông báo trên trang danh sách đầy đủ
        $(document).on('click', '.lms-notif-link[data-notif-id]', function (e) {
            var $item = $(this);
            var link = $item.attr('href');
            var notifId = $item.data('notif-id');
            if (notifId && LMS.notif.urls.markRead) {
                e.preventDefault();
                markRead(notifId, link);
            }
        });
    });
})(jQuery);
