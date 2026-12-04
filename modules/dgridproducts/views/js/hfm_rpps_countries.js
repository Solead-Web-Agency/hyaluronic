/**
 * [HFM 30/11/2026] Grille produits — colonne « Soumis à RPPS hors FR ».
 * Un clic sur la cellule ouvre la liste des pays (choix multiple, recherche) ; « Enregistrer » envoie
 * la sélection (action set_rpps_countries). Dans ces pays, le site exige à la commande un numéro de
 * médecin (non vérifié) et la case « je suis médecin » ; la France reste gérée par « Soumis à RPPS ».
 *
 * [HFM 03/12/2026] Action groupée « Pays « soumis à RPPS hors FR »… » : la même liste pour TOUS les
 * produits cochés, avec trois choix (ajouter ces pays / remplacer la liste / retirer ces pays),
 * action set_rpps_countries_bulk. Les cellules de la grille sont mises à jour sans recharger la page.
 */
(function ($) {
    'use strict';
    if (!$) { return; }

    var countries = null;   // [{iso, name}], chargé au premier clic
    var $panel = null;      // panneau ouvert
    var $owner = null;      // bouton de la ligne en cours (null pour l'action groupée)
    var bulkIds = null;     // identifiants des produits cochés (action groupée), sinon null

    function esc(s) { return $('<div>').text(String(s)).html(); }

    function close() {
        if ($panel) { $panel.remove(); $panel = null; }
        $owner = null;
        bulkIds = null;
    }

    function label(isos) { return isos.length ? isos.join(', ') : '—'; }

    /** Charge la liste des pays une seule fois, puis appelle done(). */
    function withCountries(done) {
        if (countries) { done(); return; }
        $.ajax({ url: ajax_url, type: 'POST', dataType: 'json', data: { ajax: true, action: 'get_rpps_country_list' } })
            .done(function (res) {
                if (res && $.isArray(res.countries)) { countries = res.countries; done(); }
                else { window.alert((res && res.error) || 'Liste des pays indisponible.'); }
            })
            .fail(function () { window.alert('Liste des pays indisponible (connexion ?).'); });
    }

    function listHtml(selected) {
        var html = '<input type="text" class="form-control hfm-rc-search" placeholder="Rechercher un pays" autocomplete="off" style="margin-bottom:6px;">'
            + '<div class="hfm-rc-list" style="max-height:240px;overflow:auto;border:1px solid #eee;padding:4px 6px;">';
        $.each(countries, function (_, c) {
            html += '<label style="display:block;font-weight:normal;margin:2px 0;cursor:pointer;" data-name="' + esc((c.name + ' ' + c.iso).toLowerCase()) + '">'
                + '<input type="checkbox" value="' + esc(c.iso) + '"' + (selected[c.iso] ? ' checked' : '') + '> '
                + esc(c.name) + ' <span style="color:#999;">(' + esc(c.iso) + ')</span></label>';
        });
        return html + '</div>';
    }

    var BOX = 'z-index:10000;background:#fff;border:1px solid #bbcdd2;border-radius:4px;box-shadow:0 6px 24px rgba(0,0,0,.18);padding:10px;text-align:left;';

    /** Liste des pays d'UN produit, sous sa cellule. */
    function open($btn) {
        close();
        $owner = $btn;
        var selected = {};
        $.each(String($btn.attr('data-countries') || '').split(','), function (_, iso) { if (iso) { selected[iso] = true; } });

        var html = '<div class="hfm-rc-panel bootstrap" style="position:absolute;width:290px;' + BOX + '">'
            + '<div style="font-weight:600;margin-bottom:6px;">Numéro de médecin exigé dans :</div>'
            + listHtml(selected)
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

    /** Liste des pays pour TOUS les produits cochés, au centre de l'écran. */
    function openBulk(ids) {
        close();
        bulkIds = ids;
        var radio = function (value, text, checked) {
            return '<label style="display:block;font-weight:normal;margin:2px 0;cursor:pointer;">'
                + '<input type="radio" name="hfm-rc-mode" value="' + value + '"' + (checked ? ' checked' : '') + '> ' + text + '</label>';
        };
        var html = '<div class="hfm-rc-panel bootstrap" style="position:fixed;top:10%;left:50%;margin-left:-180px;width:360px;max-width:94vw;' + BOX + '">'
            + '<div style="font-weight:600;margin-bottom:2px;">Soumis à RPPS hors FR — ' + ids.length + ' produit' + (ids.length > 1 ? 's' : '') + ' coché' + (ids.length > 1 ? 's' : '') + '</div>'
            + '<div style="font-size:12px;color:#6c868e;margin-bottom:8px;">Pays où un numéro de médecin est exigé à la commande.</div>'
            + listHtml({})
            + '<div style="margin-top:8px;">'
            + radio('add', 'Ajouter ces pays à ceux déjà cochés', true)
            + radio('replace', 'Remplacer la liste par ces pays (aucun pays coché = tout retirer)', false)
            + radio('remove', 'Retirer ces pays', false)
            + '</div>'
            + '<div class="hfm-rc-msg" style="color:#c0392b;font-size:12px;min-height:16px;margin-top:4px;"></div>'
            + '<div style="text-align:right;margin-top:4px;">'
            + '<button type="button" class="btn btn-default btn-sm hfm-rc-cancel">Annuler</button> '
            + '<button type="button" class="btn btn-primary btn-sm hfm-rc-save">Appliquer aux ' + ids.length + ' produit' + (ids.length > 1 ? 's' : '') + '</button></div></div>';
        $panel = $(html).appendTo('body');
        $panel.find('.hfm-rc-search').focus();
    }

    function save() {
        if (!$panel) { return; }
        var isos = $panel.find('.hfm-rc-list input:checked').map(function () { return this.value; }).get();
        var $msg = $panel.find('.hfm-rc-msg').text('');
        var $save = $panel.find('.hfm-rc-save');
        var failed = function (text) {
            $msg.text(text);
            if ($panel) { $panel.find('.hfm-rc-save').prop('disabled', false); }
        };

        if (bulkIds) {
            var mode = $panel.find('input[name="hfm-rc-mode"]:checked').val() || 'add';
            if (!isos.length && mode !== 'replace') { $msg.text('Cochez au moins un pays.'); return; }
            if (!isos.length && !window.confirm('Retirer TOUS les pays des ' + bulkIds.length + ' produits cochés ?')) { return; }
            $save.prop('disabled', true);
            $.ajax({
                url: ajax_url,
                type: 'POST',
                dataType: 'json',
                data: { ajax: true, action: 'set_rpps_countries_bulk', ids: bulkIds.join(','), countries: isos.join(','), mode: mode }
            }).done(function (res) {
                if (!res || res.error || !res.results) { failed((res && res.error) || 'Enregistrement impossible.'); return; }
                $.each(res.results, function (id, list) {
                    $('.hfm-rpps-countries[data-id-product="' + id + '"]').attr('data-countries', list.join(',')).text(label(list));
                });
                close();
                if (typeof window.showSuccessMessage === 'function') {
                    window.showSuccessMessage(res.updated + ' produit' + (res.updated > 1 ? 's' : '') + ' mis à jour.');
                }
            }).fail(function () { failed('Enregistrement impossible (connexion ?).'); });
            return;
        }

        if (!$owner) { return; }
        var $btn = $owner;
        $save.prop('disabled', true);
        $.ajax({
            url: ajax_url,
            type: 'POST',
            dataType: 'json',
            data: { ajax: true, action: 'set_rpps_countries', id_product: $btn.attr('data-id-product'), countries: isos.join(',') }
        }).done(function (res) {
            if (!res || res.error || !$.isArray(res.countries)) { failed((res && res.error) || 'Enregistrement impossible.'); return; }
            $btn.attr('data-countries', res.countries.join(',')).text(label(res.countries));
            close();
        }).fail(function () { failed('Enregistrement impossible (connexion ?).'); });
    }

    $(document).on('click', '.hfm-rpps-countries', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var $btn = $(this);
        if ($owner && $owner[0] === this) { close(); return; }
        withCountries(function () { open($btn); });
    });

    // Action groupée : le lien du menu « Actions groupées » envoie normalement le formulaire. On
    // l'intercepte en phase de capture (avant son onclick) pour ouvrir la liste des pays à la place.
    document.addEventListener('click', function (e) {
        var a = e.target && e.target.closest ? e.target.closest('a[onclick*="submitBulkrppsCountries"]') : null;
        if (!a) { return; }
        e.preventDefault();
        e.stopPropagation();
        var ids = $('input[name="productBox[]"]:checked').map(function () { return this.value; }).get();
        $(a).closest('.bulk-actions').removeClass('open');
        if (!ids.length) { window.alert('Cochez d\'abord les produits concernés.'); return; }
        withCountries(function () { openBulk(ids); });
    }, true);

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
