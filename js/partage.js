/*
 * Les boutons de partage (cf. share_buttons(), helpers/location.php), dans tous les thèmes : copier le lien, et le menu de
 * partage de l'appareil quand le navigateur en a un — son bouton arrive caché, il ne promet rien ailleurs. Ce comportement
 * vivait dans le thème « dungeon », et avait disparu avec lui : les deux boutons ne faisaient plus rien.
 *
 * Les textes viennent du serveur, posés sur le groupe de boutons (`data-share-copie`, `data-share-echec`).
 */
NF.ready(function(){
	var natif = typeof navigator.share === 'function';

	function montrer(){
		if (!natif){ return; }
		document.querySelectorAll('.nf-share-native[hidden]').forEach(function(bouton){ bouton.hidden = false; });
	}

	montrer();
	document.addEventListener('nf.load', montrer); // un contenu arrivé après la page

	function copier(boite, bouton){
		var adresse = boite.getAttribute('data-share-url');

		NF.copier(adresse).then(function(){
			var icone = bouton.querySelector('i');

			if (icone && !bouton.dataset.copie){
				var avant = icone.className;
				bouton.dataset.copie = '1';
				icone.className = 'fas fa-check';
				setTimeout(function(){ icone.className = avant; delete bouton.dataset.copie; }, 1500);
			}

			if (typeof notify === 'function'){ notify(boite.getAttribute('data-share-copie')); }
		}, function(){
			// Le navigateur refuse la copie : l'adresse se montre, sélectionnée, pour la copier à la main.
			window.prompt(boite.getAttribute('data-share-echec'), adresse);
		});
	}

	document.addEventListener('click', function(e){
		var bouton = e.target.closest('.nf-share-native, .nf-share-copy');
		var boite  = bouton && bouton.closest('.nf-share');

		if (!boite){ return; }

		if (bouton.classList.contains('nf-share-copy')){
			copier(boite, bouton);
			return;
		}

		navigator.share({
			title: boite.getAttribute('data-share-title'),
			url: boite.getAttribute('data-share-url')
		}).catch(function(erreur){
			// Le visiteur a refermé le menu : c'est son choix, rien à faire. Toute autre raison : le lien se copie.
			if (!erreur || erreur.name !== 'AbortError'){
				copier(boite, boite.querySelector('.nf-share-copy'));
			}
		});
	});
});
