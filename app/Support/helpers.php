<?php

if (! function_exists('esc_html')) {
    function esc_html($text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}

if (! function_exists('esc_attr')) {
    function esc_attr($text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}

if (! function_exists('esc_url')) {
    function esc_url($url): string
    {
        return filter_var((string) $url, FILTER_SANITIZE_URL) ?: '';
    }
}

if (! function_exists('selected')) {
    function selected($selected, $current = true, $echo = true): string
    {
        $result = ((string) $selected === (string) $current) ? 'selected="selected"' : '';
        if ($echo) {
            echo $result;
        }

        return $result;
    }
}

if (! function_exists('checked')) {
    function checked($checked, $current = true, $echo = true): string
    {
        $result = ((string) $checked === (string) $current) ? 'checked="checked"' : '';
        if ($echo) {
            echo $result;
        }

        return $result;
    }
}

if (! function_exists('mysql2date')) {
    function mysql2date($format, $date): string
    {
        if (empty($date)) {
            return '';
        }
        $ts = is_numeric($date) ? (int) $date : strtotime($date);

        return $ts ? date($format, $ts) : '';
    }
}

if (! function_exists('wp_date')) {
    function wp_date($format, $timestamp = null): string
    {
        return date($format, $timestamp ?? time());
    }
}

if (! function_exists('wp_timezone_string')) {
    function wp_timezone_string(): string
    {
        return config('app.timezone', 'Asia/Dubai');
    }
}
