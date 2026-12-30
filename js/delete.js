/*
 * La suppression confirmée dans une fenêtre : a.delete l'ouvre, a.delete-confirm (rendu par form.php) l'envoie.
 *
 * Le serveur répond « OK », une redirection en JSON, ou un fragment : la confirmation entière quand elle est refusée, ou une
 * simple raison. Le fragment remplace TOUT le contenu de la fenêtre : rangé dans son corps, il y dessinait une seconde
 * fenêtre, avec la même question et aucune raison (2026-12-30).
 */
NF.ready(function(){
	var en_cours = false;

	function redirection(data){
		var json = null;
		try { json = JSON.parse(data); } catch (e) {}

		if (!json || typeof json !== 'object' || typeof json.redirect === 'undefined'){ return false; }

		var ici = window.location.pathname === json.redirect.split('#')[0];
		window.location.href = json.redirect;
		if (ici){ location.reload(); }

		return true;
	}

	/*
	 * Une page entière au lieu d'un fragment : le serveur a refusé et renvoyé ailleurs — la démonstration, sur ce qu'elle
	 * protège, ou la connexion quand la session a expiré. Elle s'affichait toute dans la fenêtre.
	 */
	function refus(data){
		if (!/^\s*<(?:!doctype|html)\b/i.test(data)){ return false; }

		notify(document.getElementById('nf-demo-bar')
			? '<?php echo addslashes($this->lang('Action désactivée sur le site de démonstration.')) ?>'
			: '<?php echo addslashes($this->lang('Action refusée : vous n’avez pas les droits nécessaires, ou votre session a expiré.')) ?>', 'warning');

		return true;
	}

	function remplir(contenu, data){
		var essai = document.createElement('template');
		essai.innerHTML = data;

		NF.setHtml(contenu, essai.content.querySelector('.modal-body') ? data
			: '<div class="modal-header"><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?php echo addslashes($this->lang('Fermer')) ?>"></button></div>'
				+ '<div class="modal-body">' + data + '</div>');
	}

	document.body.addEventListener('click', function(e){
		var trigger = e.target.closest('a.delete');
		if (!trigger){ return; }
		e.preventDefault();

		// Un double clic n'ouvre pas deux fenêtres.
		if (en_cours){ return; }
		en_cours = true;

		NF.ajax({ url: trigger.getAttribute('href'), dataType: 'text' }).then(function(data){
			if (redirection(data) || refus(data)){ return; }

			var wrapper = document.createElement('div');
			wrapper.innerHTML = '<div class="modal fade" tabindex="-1" role="dialog">'
				+ '<div class="modal-dialog"><div class="modal-content"></div></div>'
				+ '</div>';

			var modalEl = wrapper.firstElementChild;
			document.body.appendChild(modalEl);
			remplir(modalEl.querySelector('.modal-content'), data);

			// Fermée, elle quitte la page : chaque clic en laissait une de plus.
			modalEl.addEventListener('hidden.bs.modal', function(){
				bootstrap.Modal.getOrCreateInstance(modalEl).dispose();
				modalEl.remove();
				trigger.focus();
			});

			bootstrap.Modal.getOrCreateInstance(modalEl).show();
		}).finally(function(){ en_cours = false; }); // un échec continue sa route : la page le dit (unhandledrejection)
	});

	// Délégué : le CSP strict refuse un onclick écrit dans la page, et la fenêtre arrive après elle.
	document.body.addEventListener('click', function(e){
		var bouton = e.target.closest('a.delete-confirm');
		if (!bouton){ return; }
		e.preventDefault();

		if (bouton.classList.contains('disabled')){ return; }
		bouton.classList.add('disabled');

		NF.ajax({
			url: bouton.getAttribute('href'),
			method: 'POST',
			body: bouton.getAttribute('data-form-id') + '[]=delete',
			dataType: 'text'
		}).then(function(data){
			if (data === 'OK'){ document.location.reload(); return; }
			if (redirection(data)){ return; }

			var contenu = bouton.closest('.modal-content');

			if (refus(data)){
				bootstrap.Modal.getOrCreateInstance(contenu.closest('.modal')).hide();
				return;
			}

			remplir(contenu, data);

			// La même question revient, avec un jeton neuf : l'ancien n'était plus valable. Il faut le dire, sans quoi le
			// bouton semble n'avoir rien fait.
			var corps = contenu.querySelector('a.delete-confirm') && contenu.querySelector('.modal-body');
			if (corps){
				corps.insertAdjacentHTML('afterbegin', '<div class="alert alert-warning" role="alert"><?php echo addslashes($this->lang('Rien n’a été supprimé : la confirmation avait expiré. Confirme à nouveau.')) ?></div>');
			}
		}).catch(function(erreur){
			bouton.classList.remove('disabled');
			throw erreur; // le message part de la page (unhandledrejection)
		});
	});
});
