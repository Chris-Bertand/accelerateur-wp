<?php
/**
 * Charge la bibliothèque matthiasmullie/minify (licence MIT).
 * L'espace de noms est préfixé pour éviter tout conflit avec une autre extension.
 */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/src/Exception.php';
require_once __DIR__ . '/src/Exceptions/BasicException.php';
require_once __DIR__ . '/src/Exceptions/FileImportException.php';
require_once __DIR__ . '/src/Exceptions/PatternMatchException.php';
require_once __DIR__ . '/src/Exceptions/IOException.php';
require_once __DIR__ . '/src/ConverterInterface.php';
require_once __DIR__ . '/src/Converter.php';
require_once __DIR__ . '/src/NoConverter.php';
require_once __DIR__ . '/src/Minify.php';
require_once __DIR__ . '/src/CSS.php';
require_once __DIR__ . '/src/JS.php';
