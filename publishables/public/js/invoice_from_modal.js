function mfwAccountsMetaRoute(name) {
    const meta = document.querySelector('meta[name="' + name + '"]');

    return meta ? meta.getAttribute('content') : null;
}

function mfwAccountsRoutePrefix() {
    let prefix = mfwAccountsMetaRoute('mfw-accounts-route-prefix') || 'mfw-accounts';

    prefix = prefix.replace(/^\/+|\/+$/g, '');

    return prefix || 'mfw-accounts';
}

function mfwAccountsBaseRoute() {
    const ajaxRoute = mfwAccountsMetaRoute('ajax-route');
    const prefix = mfwAccountsRoutePrefix();
    const path = window.location && window.location.pathname ? window.location.pathname : '';
    const marker = '/' + prefix;
    const markerIndex = path.indexOf(marker);

    if (ajaxRoute) {
        return ajaxRoute.replace(/\/ajax(?:\?.*)?$/, '');
    }

    if (markerIndex !== -1) {
        return path.substring(0, markerIndex + marker.length);
    }

    return base_url(prefix);
}

function mfwAccountsBackendRoute(path) {
    const base = mfwAccountsBaseRoute().replace(/\/+$/, '');
    const suffix = String(path || '').replace(/^\/+/, '');

    return suffix ? base + '/' + suffix : base;
}

function mfwAccountsRouteFromTemplate(metaName, token, value, fallback) {
    const template = mfwAccountsMetaRoute(metaName);

    if (!template) {
        return fallback;
    }

    return template.replace(token, encodeURIComponent(value));
}

function bindSendInvoiceByMail() {
    bindInvoiceMailerPreview();
    bindInvoiceMailerFooter();

    $('.confirm-send-invoice').off('click').on('click', function (e) {
        e.preventDefault();

        const $btn = $(this);
        // IMPORTANT: Use attr() not data() - jQuery's data() caches values
        // and won't reflect updates made by the modal component
        const hash = $btn.attr('data-identifier');
        const modalBody = $('#mfw-simple-modal').find('.modal-body');
        const messageContainer = modalBody.find('.invoice-mailer-messages');
        const ajaxTarget = messageContainer.length ? messageContainer : modalBody;

        if (!hash) {
            console.error('No hash identifier found on button');
            return false;
        }

        const selected = modalBody.find('.invoice-mailer-recipients input:checked');
        if (!selected.length || $btn.prop('disabled')) {
            return false;
        }

        $btn.prop('disabled', true);
        setVeil(modalBody);
        mfwAjax(
            'action=sendInvoiceFromModal&hash=' + encodeURIComponent(hash) +
            '&callback=sendMailFromModalResponse&modal_id=mfw-simple-modal&' + selected.serialize(),
            ajaxTarget
        ).always(function (result) {
            if (!result.callback && modalBody.has(selected).length) {
                removeVeil();
                $btn.prop('disabled', false);
            }
        });
    });
}

function bindInvoiceMailerFooter() {
    const modal = $('#mfw-simple-modal');
    const footer = modal.find('.modal-footer');
    const confirmButton = modal.find('.btn-confirm');

    let actionsRight = modal.find('.modal-actions-right');

    if (!footer.length || !confirmButton.hasClass('confirm-send-invoice')) {
        if (actionsRight.length) {
            if (confirmButton.length && actionsRight.has(confirmButton).length) {
                footer.append(confirmButton);
            }
            if (!actionsRight.children().length) {
                actionsRight.remove();
            }
        }
        return;
    }

    if (!actionsRight.length) {
        actionsRight = $('<div class="modal-actions-right d-flex align-items-center gap-2 ms-auto"></div>');
        footer.append(actionsRight);
    }

    if (confirmButton.length && !actionsRight.has(confirmButton).length) {
        actionsRight.append(confirmButton);
    }
}

function bindInvoiceMailerPreview() {
    const modalEl = document.getElementById('mfw-simple-modal');
    if (!modalEl) {
        return;
    }

    modalEl.removeEventListener('show.bs.modal', handleInvoiceMailerPreviewShow);
    modalEl.addEventListener('show.bs.modal', handleInvoiceMailerPreviewShow);

    modalEl.removeEventListener('hidden.bs.modal', handleInvoiceMailerPreviewHidden);
    modalEl.addEventListener('hidden.bs.modal', handleInvoiceMailerPreviewHidden);
}

function handleInvoiceMailerPreviewShow(event) {
    const trigger = event.relatedTarget;
    if (!trigger) {
        return;
    }

    const confirmButton = $('#mfw-simple-modal').find('.btn-confirm');
    if (!confirmButton.hasClass('confirm-send-invoice')) {
        return;
    }

    const hash = $(trigger).attr('data-identifier');
    if (!hash) {
        return;
    }

    const modalDialog = $('#mfw-simple-modal').find('.modal-dialog');
    const modalBody = $('#mfw-simple-modal').find('.modal-body');
    const isDesktop = window.innerWidth >= 680;
    modalDialog.css({
        width: isDesktop ? '620px' : '100%',
        maxWidth: isDesktop ? '620px' : '100%',
        margin: '0 auto',
    });
    modalBody.css('padding', '0');

    const url = mfwAccountsRouteFromTemplate(
        'mfw-accounts-invoice-mail-preview-route-template',
        '__MFW_INVOICE_HASH__',
        hash,
        mfwAccountsBackendRoute('invoices/mail-preview/' + encodeURIComponent(hash))
    );
    modalBody.html(
        '<div class="invoice-mailer-meta" style="padding: 12px 0 8px;">' +
            '<div class="invoice-mailer-messages" style="padding: 0 20px 12px;"></div>' +
            '<div class="invoice-mailer-meta-content" style="padding: 0 20px;"></div>' +
            '<div class="invoice-mailer-meta-alert" style="padding: 10px 20px 0;"></div>' +
        '</div>' +
        '<div class="invoice-mailer-preview" style="width: 100%; max-width: 620px; margin: 0 auto;">' +
            '<iframe title="Invoice preview" class="w-100 border-0" style="height: 220px;" src="about:blank"></iframe>' +
        '</div>'
    );

    loadInvoiceMailerMeta(hash, modalBody);

    const iframe = modalBody.find('iframe').get(0);
    if (!iframe) {
        return;
    }

    removeVeil();
    setVeil(modalBody);

    iframe.onload = function () {
        try {
            const doc = iframe.contentDocument || iframe.contentWindow.document;
            const height = doc.documentElement.scrollHeight || doc.body.scrollHeight;
            iframe.style.height = height + 'px';
        } catch (e) {
            iframe.style.height = '80vh';
        }
        removeVeil();
    };

    iframe.src = url;
}

function handleInvoiceMailerPreviewHidden() {
    const modalDialog = $('#mfw-simple-modal').find('.modal-dialog');
    $('#mfw-simple-modal .btn-confirm').prop('disabled', false);
    modalDialog.css({
        width: '',
        maxWidth: '',
        margin: '',
    });

    const modalBody = $('#mfw-simple-modal').find('.modal-body');
    modalBody.css('padding', '');
    const iframe = modalBody.find('iframe').get(0);
    if (iframe) {
        iframe.src = 'about:blank';
    }
    removeVeil();
}

function loadInvoiceMailerMeta(hash, modalBody) {
    const confirmButton = $('#mfw-simple-modal .btn-confirm').prop('disabled', true);
    const metaContainer = modalBody.find('.invoice-mailer-meta-content');
    const alertContainer = modalBody.find('.invoice-mailer-meta-alert');
    if (!metaContainer.length) {
        return;
    }

    if (alertContainer.length) {
        alertContainer.empty().addClass('d-none');
    }

    const ajaxUrl = $('meta[name="ajax-route"]').attr('content');
    if (!ajaxUrl) {
        metaContainer.html('<div class="text-muted small">Email</div><div class="fw-semibold">—</div>');
        return;
    }

    metaContainer.html('<div class="text-muted small">Email</div><div class="fw-semibold">...</div>');

    $.ajax({
        url: ajaxUrl,
        type: 'POST',
        dataType: 'json',
        headers: {
            'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content'),
        },
        data: {
            action: 'validateAccountEmail',
            hash: hash,
        },
    }).done(function (result) {
        if (!modalBody.has(metaContainer).length) {
            return;
        }

        const data = result && result.data;
        if (!data || !Array.isArray(data.recipients)) {
            metaContainer.text('—');
            return;
        }

        const labels = data.labels;
        const blocked = data.has_cyrillic && !data.is_cyrillic_locale;
        metaContainer.empty();
        if (!data.is_valid || data.is_fake) {
            $('<a class="d-block text-danger mb-2"></a>')
                .attr('href', data.edit_url)
                .text(labels.main_email + ' · ' + labels.invalid_email_short)
                .appendTo(metaContainer);
        }

        if (blocked) {
            alertContainer.removeClass('d-none').append(
                $('<div class="alert alert-warning mb-0" role="alert"></div>').text(labels.cyrillic_warning)
            );
        }

        const choices = $('<fieldset class="invoice-mailer-recipients mb-0"></fieldset>').appendTo(metaContainer);
        $('<legend class="small text-muted border-0 pb-0 mb-1"></legend>').text(labels.email).appendTo(choices);
        data.recipients.forEach(function (recipient) {
            const row = $('<label class="d-flex align-items-center gap-2 py-1 text-break"></label>').appendTo(choices);
            $('<input class="form-check-input flex-shrink-0 m-0" type="checkbox" name="recipient_ids[]">')
                .val(recipient.id)
                .prop('checked', recipient.main)
                .appendTo(row);
            const name = recipient.main ? labels.main_email : recipient.name;
            const text = $('<span></span>').appendTo(row);
            if (name) {
                $('<strong></strong>').text(name + ' · ').appendTo(text);
            }
            text.append(document.createTextNode(recipient.email));
        });

        function updateSendButton() {
            confirmButton.prop('disabled', blocked || !choices.find('input:checked').length);
        }

        choices.on('change', updateSendButton);
        updateSendButton();
    }).fail(function () {
        metaContainer.text('—');
    });
}
