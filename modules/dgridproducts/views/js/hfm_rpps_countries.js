/**
 * [HFM 30/11/2026] Grille produits — colonne « Soumis à RPPS hors FR ».
 * Un clic sur la cellule ouvre la liste des pays (choix multiple, recherche) ; « Enregistrer » envoie
 * la sélection (action set_rpps_countries). Dans ces pays, le site exige à la commande un numéro de
 * médecin (non vérifié) et la case « je suis médecin » ; la France reste gérée par « Soumis à RPPS ».
 */
(function ($) {
    'use strict';
    if (!$) { return; }

    var countries = null;   // [{iso, name}], chargé au premier clic
    var $panel = null;      // panneau ouvert
    var $owner = null;      // bouton de la ligne en cours

    function esc(s) { return $('<div>').text(String(s)).html(); }

    function close() {
        if ($panel) { $panel.remove(); $panel = null; $owner = null; }
    }

    function label(isos) { return isos.length ? isos.join(', ') : '—'; }

    function open($btn) {
        close();
        $owner = $btn;
        var selected = {};
        $.each(String($btn.attr('data-countries') || '').split(','), function (_, iso) { if (iso) { selected[iso] = true; } });

        var html = '<div class="hfm-rc-panel bootstrap" style="position:absolute;z-index:10000;width:290px;background:#fff;border:1px solid #bbcdd2;border-radius:4px;box-shadow:0 6px 24px rgba(0,0,0,.18);padding:10px;text-align:left;">'
            + '<div style="font-weight:600;margin-bottom:6px;">Numéro de médecin exigé dans :</div>'
            + '<input type="text" class="form-control hfm-rc-search" placeholder="Rechercher un pays" autocomplete="off" style="margin-bottom:6px;">'
            + '<div class="hfm-rc-list" style="max-height:240px;overflow:auto;border:1px solid #eee;padding:4px 6px;">';
        $.each(countries, function (_, c) {
            html += '<label style="display:block;font-weight:normal;margin:2px 0;cursor:pointer;" data-name="' + esc((c.name + ' ' + c.iso).toLowerCase()) + '">'
                + '<input type="checkbox" value="' + esc(c.iso) + '"' + (selected[c.iso] ? ' checked' : '') + '> '
                + esc(c.name) + ' <span style="color:#999;">(' + esc(c.iso) + ')</span></label>';
        });
        html += '</div>'
            + '<div class="hfm-rc-msg" style="color:#c0392b;font-size:12px;min-height:16px;margin-top:4px;"></div>'
            + '<div style="display:flex;justify-content:space-between;gap:6px;margin-top:4px;">'
            + '<button type="button" class="btn btn-default btn-sm hfm-rc-none">Aucun pays</button>'
            + '<span><button type="button" class="btn btn-default btn-sm hfm-rc-cancel">Annuler</button> '
            + '<button type="button" class="btn btn-primary btn-sm hfm-rc-save">Enregistrer</button></span></div></div>';

        $panel = $(html).appendTo('body');
        var off = $btn.offset();
        var left = Math.max(8, Math.min(off.left, $(window).width() - 306));
        $panel.css({ top: off.top + $btn.outerHeight() + 4, left: left });
        // Pays déjà cochés en tête de liste.
        var $list = $panel.find('.hfm-rc-list');
        $list.find('input:checked').closest('label').prependTo($list);
        $panel.find('.hfm-rc-search').focus();
    }

    function save() {
        if (!$panel || !$owner) { return; }
        var isos = $panel.find('.hfm-rc-list input:checked').map(function () { return this.value; }).get();
        var $btn = $owner;
        var $msg = $panel.find('.hfm-rc-msg').text('');
        $panel.find('.hfm-rc-save').prop('disabled', true);
        $.ajax({
            url: ajax_url,
            type: 'POST',
            dataType: 'json',
            data: { ajax: true, action: 'set_rpps_countries', id_product: $btn.attr('data-id-product'), countries: isos.join(',') }
        }).done(function (res) {
            if (!res || res.error || !$.isArray(res.countries)) {
                $msg.text((res && res.error) || 'Enregistrement impossible.');
                if ($panel) { $panel.find('.hfm-rc-save').prop('disabled', false); }
                return;
            }
            $btn.attr('data-countries', res.countries.join(',')).text(label(res.countries));
            close();
        }).fail(function () {
            $msg.text('Enregistrement impossible (connexion ?).');
            if ($panel) { $panel.find('.hfm-rc-save').prop('disabled', false); }
        });
    }

    $(document).on('click', '.hfm-rpps-countries', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var $btn = $(this);
        if ($owner && $owner[0] === this) { close(); return; }
        if (countries) { open($btn); return; }
        $btn.prop('disabled', true);
        $.ajax({ url: ajax_url, type: 'POST', dataType: 'json', data: { ajax: true, action: 'get_rpps_country_list' } })
            .done(function (res) {
                if (res && $.isArray(res.countries)) { countries = res.countries; open($btn); }
                else { window.alert((res && res.error) || 'Liste des pays indisponible.'); }
            })
            .fail(function () { window.alert('Liste des pays indisponible (connexion ?).'); })
            .always(function () { $btn.prop('disabled', false); });
    });

    $(document).on('input', '.hfm-rc-search', function () {
        var q = $.trim(String(this.value).toLowerCase());
        $panel.find('.hfm-rc-list label').each(function () {
            $(this).toggle(!q || String($(this).attr('data-name')).indexOf(q) !== -1);
        });
    });
    $(document).on('click', '.hfm-rc-none', function () { if ($panel) { $panel.find('.hfm-rc-list input').prop('checked', false); } });
    $(document).on('click', '.hfm-rc-cancel', close);
    $(document).on('click', '.hfm-rc-save', save);
    $(document).on('click', '.hfm-rc-panel', function (e) { e.stopPropagation(); });
    $(document).on('click', function () { close(); });
    $(document).on('keydown', function (e) { if (e.key === 'Escape') { close(); } });
})(window.jQuery);
