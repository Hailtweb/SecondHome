<?php
/**
 * SecondHome - Gemini AI Configuration
 * File: Src/Backend/config/ai_config.php
 * Lưu trữ API Key cho Trợ lý AI Tìm Phòng SecondHome (Mini-RAG).
 */

if (is_file(__DIR__ . '/secrets.local.php')) {
    require_once __DIR__ . '/secrets.local.php';
}
if (!defined('SECONDHOME_GEMINI_API_KEY')) {
    define('SECONDHOME_GEMINI_API_KEY', getenv('SECONDHOME_GEMINI_API_KEY') ?: '');
}
if (!defined('SECONDHOME_GEMINI_MODELS')) {
    define('SECONDHOME_GEMINI_MODELS', ['gemini-3.5-flash-lite', 'gemini-3-flash', 'gemini-2.5-flash-lite']);
}
