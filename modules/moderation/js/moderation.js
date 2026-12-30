/**
 * Moderation client-side : ouvre le modal "Signaler" depuis n'importe où.
 *
 * Usage HTML :
 *   <a class="btn btn-sm btn-link" data-moderation-report
 *      data-target-type="forum_message"
 *      data-target-id="123"
 *      data-url="/fr/forum/topic/...">
 *     <i class="fas fa-flag"></i> Signaler
 *   </a>
 *
 * Charge le HTML du modal en AJAX puis l'injecte dans body.
 */
(function(){
	'use strict';

	var MODAL_ID = 'nf-moderation-report-modal';

	function ensureModalShell(){
		if (document.getElementById(MODAL_ID)) return document.getElementById(MODAL_ID);
		var div = document.createElement('div');
		div.id = MODAL_ID;
		div.className = 'modal fade';
		div.setAttribute('tabindex', '-1');
		div.setAttribute('role', 'dialog');
		div.innerHTML = '<div class="modal-dialog modal-dialog-centered" role="document"><div class="modal-content" id="nf-moderation-report-content"></div></div>';
		document.body.appendChild(div);
		return div;
	}

	function openReportModal(targetType, targetId, url){
		var $shell = ensureModalShell();
		var $content = document.getElementById('nf-moderation-report-content');
		$content.innerHTML = '<div class="modal-body text-center py-5"><i class="fas fa-spinner fa-spin fa-2x"></i></div>';

		// Show modal first (instant feedback)
		bootstrap.Modal.getOrCreateInstance($shell).show();

		var qs = '?type=' + encodeURIComponent(targetType) +
		         '&id='   + encodeURIComponent(targetId)   +
		         '&url='  + encodeURIComponent(url || window.location.pathname + window.location.hash);

		// NF.ajax rejette une page d'erreur, qui s'affichait dans la fenêtre.
		NF.ajax({ url: '<?php echo \url('ajax/moderation/report-modal') ?>' + qs, dataType: 'text' })
			.then(function(html){ NF.setHtml($content, html); })
			.catch(function(){
				$content.innerHTML = '<div class="modal-body"><div class="alert alert-danger"><?php echo addslashes($this->lang('Erreur de chargement.')) ?></div></div>';
			});
	}

	// Délégation : tout élément avec data-moderation-report devient cliquable
	document.addEventListener('click', function(e){
		var target = e.target.closest('[data-moderation-report]');
		if (!target) return;
		e.preventDefault();
		var t  = target.getAttribute('data-target-type');
		var id = target.getAttribute('data-target-id');
		var url = target.getAttribute('data-url') || '';
		if (!t || !id) {
			console.warn('moderation: data-target-type et data-target-id requis');
			return;
		}
		openReportModal(t, id, url);
	});

	// L'envoi vit ici, pas dans la fenêtre : un script qui arrive avec elle ne s'exécute que si le navigateur dit d'où part la
	// requête, ce qu'il ne fait pas sur un site en HTTP.
	document.addEventListener('click', function(e){
		var bouton = e.target.closest('#moderation-report-submit');
		var form   = document.getElementById('moderation-report-form');
		if (!bouton || !form || bouton.disabled) return;

		function dire(genre, texte, icone){
			var resultat = document.getElementById('moderation-report-result');
			resultat.style.display = 'block';
			var alerte = document.createElement('div');
			alerte.className = 'alert alert-' + genre;
			alerte.setAttribute('role', 'alert');
			if (icone){
				var i = document.createElement('i');
				i.className = 'fas ' + icone;
				alerte.append(i, ' ');
			}
			alerte.append(texte);
			resultat.replaceChildren(alerte);
		}

		var donnees = new FormData(form);
		if (!donnees.get('reason')) {
			dire('warning', '<?php echo addslashes($this->lang('Choisis une raison.')) ?>');
			return;
		}

		var libelle = Array.from(bouton.childNodes);
		bouton.disabled = true;
		bouton.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <?php echo addslashes($this->lang('Envoi…')) ?>';

		function rendre(){ bouton.disabled = false; bouton.replaceChildren.apply(bouton, libelle); }
		function fermer(delai){ setTimeout(function(){ bootstrap.Modal.getOrCreateInstance(document.getElementById(MODAL_ID)).hide(); }, delai); }

		fetch('<?php echo \url('ajax/moderation/report') ?>', { method: 'POST', body: donnees, credentials: 'same-origin' })
			.then(function(r){ return r.json(); })
			.then(function(data){
				if (data.ok && data.duplicate) {
					dire('info', '<?php echo addslashes($this->lang('Tu as déjà signalé ce contenu : un modérateur va l’examiner.')) ?>', 'fa-info-circle');
					fermer(2500);
				} else if (data.ok) {
					dire('success', '<?php echo addslashes($this->lang('Signalement envoyé. Un modérateur va l\'examiner.')) ?>', 'fa-check');
					fermer(1500);
				} else if (data.error === 'rate_limit_or_dup') {
					dire('warning', '<?php echo addslashes($this->lang('Limite atteinte : tu peux signaler %d contenus par heure.')) ?>'.replace('%d', form.dataset.limite));
					rendre();
				} else if (data.error === 'context_required') {
					dire('warning', '<?php echo addslashes($this->lang('Contexte requis : décris où trouver le contenu (15 caractères minimum).')) ?>');
					rendre();
				} else {
					dire('danger', '<?php echo addslashes($this->lang('Erreur lors de l\'envoi.')) ?>');
					rendre();
				}
			})
			.catch(function(){
				dire('danger', '<?php echo addslashes($this->lang('Erreur réseau.')) ?>');
				rendre();
			});
	});

	// Expose API global pour appel JS direct si besoin
	window.NFModeration = {
		report: openReportModal
	};
})();
