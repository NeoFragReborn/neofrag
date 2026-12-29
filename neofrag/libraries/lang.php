<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

namespace NF\NeoFrag\Libraries;

use NF\NeoFrag\Library;

class Lang extends Library
{
	static protected $_objects = [];

	static protected function _get($caller, $language, $locale, $key)
	{
		static $locales = [];

		if (!isset($locales[$caller_name = get_class($caller)][$key]))
		{
			$locales[$caller_name][$key] = NULL;

			foreach (NeoFrag()->config->langs ?: [NeoFrag()->config->lang] as $lang)
			{
				$result = NULL;

				if ($language == $lang->info()->name || ($result = $lang($caller, $key, $language, $locale)))
				{
					$locales[$caller_name][$key] = [$result ?: $locale, $lang];
					break;
				}
			}
		}

		return $locales[$caller_name][$key];
	}

	protected $_name;
	protected $_args;
	protected $_locale;

	public function __invoke($name)
	{
		if (is_object($name))
		{
			return $name;
		}

		$args = func_get_args();

		array_walk($args, function(&$a){
			// Un objet seulement : sur un texte, method_exists() cherche une CLASSE de ce nom et la fait charger, et ce
			// texte est souvent une saisie — « Aucun résultat trouvé pour … » (2026-12-29).
			if (is_object($a) && method_exists($a, '__toString'))
			{
				$a = $a->__toString();
			}
		});

		if (!isset(static::$_objects[$caller = get_class($this->__caller)][$key = serialize($args)]))
		{
			$this->_args = $args;
			$this->_name = array_shift($this->_args);

			static::$_objects[$caller][$key] = $this;
		}

		return static::$_objects[$caller][$key];
	}

	/**
	 * Le texte SOURCE, en français, sans le traduire : pour un texte qu'on écrit en base et qu'un widget traduit à chaque
	 * affichage — les liens qu'un thème pose à son installation. Traduits à l'écriture, ils restaient dans la langue de
	 * l'administrateur qui activait le thème : « Home » pour tous les visiteurs (m34, 2026-10-15). L'appel reste
	 * `lang('…')`, que les contrôles des traductions voient.
	 */
	public function source(): string
	{
		return (string) $this->_name;
	}

	public function __toString()
	{
		if ($this->_locale === NULL)
		{
			$locale   = $this->_name;
			$args     = $this->_args;
			$language = isset($this->__caller) && is_a($this->__caller, 'NF\NeoFrag\Loadables\Addon') && !empty($this->__caller->info()->language) ? $this->__caller->info()->language : 'fr';
			$key      = hash('crc32b', $locale);

			if ($result = static::_get($this->__caller, $language, $locale, $key))
			{
				list($locale, $lang) = $result;
			}
			else
			{
				if (nf_traductions_actives() && $this->db()->from('nf_log_i18n')->where('language', $language)->where('key', $key)->where('file', $class = get_class($this->__caller))->empty())
				{
					NeoFrag()->model2('log_i18n')->set('language', $language)->set('key', $key)->set('locale', $locale)->set('file', $class)->create();
				}

				trigger_error('Unfound lang: '.$locale, E_USER_WARNING);
			}

			if ($args)
			{
				if (in_string('|', $locale))
				{
					$n      = NULL;
					$locale = explode('|', $locale);
					$count  = count($locale);

					foreach ($locale as $i => &$l)
					{
						if (preg_match('/^\{(\d+?)\}|\[(\d+?),(\d+?|Inf)\]/', $l, $match))
						{
							$n = end($match);

							if ($n == 'Inf')
							{
								break;
							}
						}
						else if ($n === NULL)
						{
							$l = '[0,1]'.$l;
							$n = 1;
						}
						else if ($i == $count - 1)
						{
							$l = '['.++$n.',Inf]'.$l;
						}
						else
						{
							$l = '{'.++$n.'}'.$l;
						}
					}

					unset($l);

					foreach ($locale as $l)
					{
						if (preg_match('/^\{(\d+)\}(.+)/', $l, $match) && $args[0] == $match[1])
						{
							$locale = $match[2];
							unset($args[0]);
							break;
						}
						else if (preg_match('/^\[(\d+),(\d+|Inf)\](.+)/', $l, $match) && $args[0] >= $match[1] && ($match[2] == 'Inf' || $args[0] <= $match[2]))
						{
							$locale = $match[3];
							unset($args[0]);
							break;
						}
					}

					if (is_array($locale))
					{
						$locale = '';
					}
				}

				array_unshift($args, $locale);
				$locale = call_user_func_array('sprintf', $args);
			}

			if (nf_traductions_visibles())
			{
				if (!isset($lang))
				{
					$lang = NeoFrag()->model2('addon')->get('language', $language);
				}

				$locale = $lang->info()->icon.$locale;
			}

			$this->_locale = $locale;
		}

		return $this->_locale;
	}
}
