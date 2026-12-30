// Les mentions du forum : « @ » dans l'éditeur propose les membres du site.
// Les suggestions sont celles de TinyMCE lui-même. L'ancienne version écoutait le champ de texte, que l'éditeur cache : elles
// ne s'ouvraient jamais (2026-12-29).
(function(){
	'use strict';

	// Les adresses ajax du site portent la langue de la page : /<langue>/ajax/<module>/<route>
	var langue   = location.pathname.match(/^\/([a-z]{2,5})\//);
	var ADRESSE  = (langue ? '/' + langue[1] : '') + '/ajax/forum/mentions/autocomplete';
	var branchee = false;

	function membres(debut){
		return fetch(ADRESSE + '?q=' + encodeURIComponent(debut), { credentials: 'same-origin' })
			.then(function(reponse){ return reponse.ok ? reponse.json() : []; })
			.then(function(liste){
				return liste.map(function(membre){ return { type: 'autocompleteitem', value: membre.username, text: membre.username }; });
			})
			.catch(function(){ return []; });
	}

	// Un pseudo à espace ou à ponctuation se cite entre guillemets.
	function mention(pseudo){
		return /^[\p{L}\p{N}_-]+$/u.test(pseudo) ? '@' + pseudo : '@"' + pseudo + '"';
	}

	function preparer(editeur){
		editeur.ui.registry.addAutocompleter('mentions', {
			trigger: '@',
			minChars: 1,
			columns: 1,
			fetch: membres,
			onAction: function(suggestion, zone, pseudo){
				editeur.selection.setRng(zone);
				editeur.insertContent(editeur.dom.encode(mention(pseudo)) + ' ');
				suggestion.hide();
			}
		});
	}

	// L'éditeur se charge avant ou après ce script, selon la page ; il faut s'y brancher avant qu'il ne crée ses champs.
	function brancher(){
		if (!branchee && window.tinymce){
			branchee = true;
			window.tinymce.on('SetupEditor', function(e){ preparer(e.editor); });
		}
	}

	brancher();
	document.addEventListener('load', brancher, true);
	document.addEventListener('DOMContentLoaded', brancher, true);
})();
