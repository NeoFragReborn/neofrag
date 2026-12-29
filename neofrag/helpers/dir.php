<?php
declare(strict_types=1);
/**
 * https://neofr.ag
 * @author: Michaël BILCOT <michael.bilcot@neofr.ag>
 */

function dir_create(): void
{
	foreach (func_get_args() as $dir)
	{
		@mkdir($dir, 0775, TRUE);
	}
}

function dir_temp(): string
{
	while (file_exists($tmp = (ini_get('upload_tmp_dir') ?: sys_get_temp_dir()).'/'.unique_id()));
	return $tmp;
}

function dir_scan($dirs = '.', $callback = NULL, $dir_callback = NULL): array
{
	$result = [];

	foreach ((array)$dirs as $dir)
	{
		if (!file_exists($dir))
		{
			continue;
		}

		foreach (scandir($dir) as $file)
		{
			if (in_array($file, ['.', '..']))
			{
				continue;
			}

			if (is_dir($path = $dir.'/'.$file))
			{
				$result = array_merge($result, dir_scan($path, $callback, $dir_callback));

				if (is_callable($dir_callback))
				{
					$dir_callback($path);
				}
			}
			else
			{
				$result[$path] = is_callable($callback) ? $callback($path) : $file;
			}
		}
	}

	return $result;
}

function dir_remove($directory): void
{
	// Un lien se retire ; ce qu'il désigne, souvent hors du site, ne se touche pas (2026-12-29).
	if (is_link($directory))
	{
		unlink($directory);
		return;
	}

	foreach (array_diff(is_dir($directory) ? (scandir($directory) ?: []) : [], ['.', '..']) as $nom)
	{
		is_dir($chemin = $directory.'/'.$nom) && !is_link($chemin) ? dir_remove($chemin) : unlink($chemin);
	}

	rmdir($directory);
}

function dir_copy($src, $dst): void
{
	dir_create($dst);

	$dir = opendir($src);

	while (($file = readdir($dir)) !== FALSE)
	{
		if (!in_array($file, ['.', '..']))
		{
			if (is_dir($src.'/'.$file))
			{
				dir_copy($src.'/'.$file, $dst.'/'.$file);
			}
			else
			{
				copy($src.'/'.$file, $dst.'/'.$file);
			}
		}
	}

	closedir($dir);
}
