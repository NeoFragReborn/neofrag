<?php /* Titres et textes saisis : échappés à l'affichage (audit du 2026-11-02). */ ?>
<p class="lead"><?php echo $this->lang('Candidature au poste de <b>%s</b>', nf_texte($role)) ?></p>
<p><?php echo $this->lang('Afin de nous faire parvenir votre candidature, merci de remplir avec attention le formulaire ci-après. Une réponse vous sera envoyée dans les plus brefs délais.') ?></p>
<h3><?php echo nf_texte($title) ?></h3>
<br />
<?php echo $form ?>
