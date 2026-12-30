/* Déclaration de la zone de téléchargement des images */
Dropzone.autoDiscover = false;

NF.ready(function(){
	if (!document.getElementById('gallery-dropzone')){ return; }

	new Dropzone('#gallery-dropzone', {
		dictDefaultMessage: '<div class="text-center"><h2><?php echo icon('fas fa-cloud-upload-alt') ?> DropZone</h2><p class="text-muted"><?php echo addslashes($this->lang('Déposez vos images dans cette zone, ou cliquez ici')) ?></p></div>',
		/* Les textes de la bibliothèque (dropzone.js garde ses valeurs d'origine, en anglais) : ils
		   s'affichent à l'utilisateur — lien de retrait, refus d'un fichier trop lourd, erreur du
		   serveur — et passent donc par les traductions du module. Les {{…}} sont remplis par Dropzone. */
		dictFallbackMessage: '<?php echo addslashes($this->lang('Votre navigateur ne permet pas de déposer des fichiers par glisser-déposer.')) ?>',
		dictFallbackText: '<?php echo addslashes($this->lang('Utilisez le formulaire ci-dessous pour envoyer vos fichiers.')) ?>',
		dictFileTooBig: '<?php echo addslashes($this->lang('Fichier trop volumineux ({{filesize}} Mio). Taille maximale : {{maxFilesize}} Mio.')) ?>',
		dictInvalidFileType: '<?php echo addslashes($this->lang('Ce type de fichier n\'est pas accepté.')) ?>',
		dictResponseError: '<?php echo addslashes($this->lang('Le serveur a répondu avec le code {{statusCode}}.')) ?>',
		dictCancelUpload: '<?php echo addslashes($this->lang('Annuler')) ?>',
		dictCancelUploadConfirmation: '<?php echo addslashes($this->lang('Voulez-vous vraiment annuler cet envoi ?')) ?>',
		dictRemoveFile: '<?php echo addslashes($this->lang('Retirer')) ?>',
		dictMaxFilesExceeded: '<?php echo addslashes($this->lang('Vous ne pouvez plus envoyer d\'autres fichiers.')) ?>',
		addRemoveLinks: true,
		/* La limite de l'hébergement : une image trop lourde le dit avant de partir. */
		maxFilesize: <?php echo round(file_upload_max_size() / 1024 / 1024, 2) ?>,
		autoProcessQueue: false,
		parallelUploads: 20,
		init: function() {
			var myDropzone   = this;
			var submitButton = document.getElementById('gallery-dropzone-add');
			var progressBar  = document.querySelector('.progress-bar');

			function hideAll(selector){ document.querySelectorAll(selector).forEach(function(el){ el.style.display = 'none'; }); }
			function showAll(selector){ document.querySelectorAll(selector).forEach(function(el){ el.style.display = ''; }); }

			/* Des fichiers attendent-ils encore de partir ? Un fichier refusé reste affiché, mais n'attend plus rien. */
			function enAttente(){ return myDropzone.files.some(function(f){ return [Dropzone.ADDED, Dropzone.QUEUED, Dropzone.UPLOADING].indexOf(f.status) !== -1; }); }

			var aMontrer = false;

			if (submitButton){ submitButton.style.display = 'none'; submitButton.disabled = false; }
			hideAll('.upload-infos');

			/* On lance l'upload sur clic du bouton */
			if (submitButton){
				submitButton.addEventListener('click', function() {
					submitButton.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <?php echo addslashes($this->lang('Téléchargement en cours...')) ?>';
					submitButton.disabled = true;
					myDropzone.processQueue();
				});
			}

			/* Event: quand un fichier est ajouté, on affiche le bouton d'upload */
			myDropzone.on('addedfile', function() {
				if (submitButton){
					submitButton.style.display = '';
					submitButton.innerHTML = '<?php echo icon('fas fa-cloud-upload-alt') ?> <?php echo addslashes($this->lang('Ajouter les images')) ?>';
					submitButton.disabled = false;
				}
				hideAll('.label-dropzone');
			});

			/* Event: fichier traité, on le retire de la DropZone. Un fichier refusé y reste, avec sa raison : retiré comme les
			   autres, il manquait à l'album sans un mot. */
			myDropzone.on('complete', function(file) {
				if (file.status === Dropzone.SUCCESS) {
					aMontrer = true;
					myDropzone.removeFile(file);
				}
				else if (!enAttente() && submitButton) {
					submitButton.style.display = 'none';
				}
				if (myDropzone.getQueuedFiles().length > 0 && myDropzone.getUploadingFiles().length > 0) {
					myDropzone.processQueue();
				}
			});

			/* Event: une erreur que le site n'a pas écrite pour la zone (page d'erreur, réponse du serveur web) : son code, pas
			   la source de la page. */
			myDropzone.on('error', function(file, message, xhr) {
				if (!xhr || (xhr.getResponseHeader('content-type') || '').indexOf('text/plain') === 0) { return; }

				file.previewElement.querySelectorAll('[data-dz-errormessage]').forEach(function(el){
					el.textContent = myDropzone.options.dictResponseError.replace('{{statusCode}}', xhr.status);
				});
			});

			/* Event: quand un fichier est supprimé */
			myDropzone.on('removedfile', function() {
				if (!enAttente()) {
					if (submitButton){ submitButton.style.display = 'none'; }
					hideAll('.upload-infos');

					if (!myDropzone.files.length) {
						showAll('.label-dropzone');

						/* Le dernier fichier refusé retiré, l'album montre ceux qui sont passés. */
						if (aMontrer) { location.reload(); }
					}
				}
			});

			/* Event: quand tous les fichiers sont upload, on masque le bouton */
			myDropzone.on('queuecomplete', function() {
				if (submitButton){ submitButton.style.display = 'none'; }
				hideAll('.upload-infos');
				if (!myDropzone.files.length) { location.reload(); }
			});

			myDropzone.on('totaluploadprogress', function(totalPercentage, totalBytesToBeSent, totalBytesSent) {
				var sizeInMB     = (totalBytesToBeSent / (1024 * 1024)).toFixed(2);
				var sentsizeInMB = (totalBytesSent / (1024 * 1024)).toFixed(2);
				if (progressBar){ progressBar.style.width = totalPercentage + '%'; }
				document.querySelectorAll('.progress-percent').forEach(function(el){
					el.innerHTML = (totalPercentage === 100)
						? '<i class="fas fa-spinner fa-spin"></i> <?php echo addslashes($this->lang('Encore un tout petit instant...')) ?>'
						: '<b><i class="fas fa-spinner fa-spin"></i> ' + Math.round(totalPercentage) + '%</b> <?php echo addslashes($this->lang('Veuillez patienter...')) ?>';
				});
				document.querySelectorAll('.progress-size').forEach(function(el){ el.innerHTML = sentsizeInMB + '/' + sizeInMB + ' <?php echo addslashes($this->lang('Mo')) ?>'; });
				showAll('.upload-infos');
			});
		}
	});
});
