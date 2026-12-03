<?php
/**
 * Plugin Name: LocalPlace - Anti-démarchage des formulaires
 * Description: Bloque le démarchage commercial envoyé par les formulaires (SEO, publicité Meta / Google Ads, « apport de chantiers », e-mails d'agences, domaine du site usurpé, messages types de robots). Règles intégrées + liste commune LocalPlace (github.com/jmoog/antispam-rules). Le démarcheur voit une fausse confirmation : rien n'est envoyé ni enregistré. Fluent Forms, formulaires Oxygen / Breakdance et formulaires maison (admin-post). Journal : Outils > Anti-démarchage.
 * Version: 1.1.0 (03/12/2026)
 * Author: LocalPlace
 */

defined('ABSPATH') || exit;

if (!class_exists('LP_AntiDemarchage')) :

final class LP_AntiDemarchage
{
    const VERSION    = '1.1.0';
    const LOG_OPTION = 'lp_antidemarchage_log';
    const RULES_URL  = 'https://raw.githubusercontent.com/jmoog/antispam-rules/main/rules.json';
    const RULES_KEY  = 'lp_antidemarchage_rules';
    const RULES_FAIL = 'lp_antidemarchage_rules_fail';

    /** Actions Oxygen / Breakdance neutralisées quand l'envoi est du démarchage. */
    const BD_ACTIONS = ['email', 'store_submission', 'webhook', 'popup', 'custom_javascript', 'slack', 'discord',
        'mailchimp', 'activecampaign', 'convertkit', 'drip', 'getresponse', 'mailerlite', 'mailpoet', 'brevo',
        'sendinblue', 'hubspot', 'zapier', 'redirect'];

    /** @var array<string, string|null> verdicts déjà calculés pour la requête en cours */
    private static $bdVerdicts = [];

    public static function init()
    {
        add_filter('fluentform/validation_errors', [__CLASS__, 'fluent'], 30, 4);
        foreach (self::BD_ACTIONS as $slug) {
            add_filter('breakdance_form_run_action_' . $slug, [__CLASS__, 'breakdanceAction'], 30, 5);
        }
        add_action('admin_init', [__CLASS__, 'adminPost'], 0);
        add_action('admin_menu', [__CLASS__, 'adminMenu']);
    }

    /* ------------------------------------------------------------------ */
    /*  Règles (renvoie la raison du blocage ou null)                       */
    /* ------------------------------------------------------------------ */
    public static function verdict(array $values)
    {
        return self::localVerdict($values) ?: self::sharedVerdict($values);
    }

    /** Règles intégrées (v1.0). */
    public static function localVerdict(array $values)
    {
        $texts  = [];
        $emails = [];
        $home   = untrailingslashit(home_url());
        foreach ($values as $v) {
            $v = trim((string) $v);
            if ($v === '' || strpos($v, $home) === 0) {
                continue; // champ vide ou URL de page du site (champ caché)
            }
            if (is_email($v)) {
                $emails[] = strtolower($v);
                continue;
            }
            $texts[] = $v;
        }
        $all = self::norm(implode(' ', $texts));

        // Phrases types de robots
        foreach (['je souhaite obtenir plus d\'informations. merci de me contacter par e-mail', 'i\'d like to subscribe to special offers'] as $tpl) {
            if (strpos($all, $tpl) !== false) {
                return 'message automatique (phrase type)';
            }
        }

        // Prospection SEO / vente en ligne
        if (preg_match('/\b(backlinks?|seo|netlinking|r[eé]f[eé]rencement|google rankings?|rankings?|chatgpt|perplexity|free shipping|\d+\s?% off|crypto|bitcoin|casino|viagra|cialis|unsubscribe|dating|porn|sexy|leads?|webdesign|wordpress|devis sign[eé]s)\b/iu', $all, $m)) {
            return 'prospection / publicité (« ' . $m[0] . ' »)';
        }

        // Démarchage publicitaire (Meta / Facebook / Google Ads, apport de chantiers)
        if (preg_match('/(\bmeta\b|\b(facebook|meta|instagram) ads\b|\bgoogle ads\b|\badwords\b|publicit[eé]s? (sur |via )?(meta|facebook|instagram|google|en ligne|cibl[eé]es?)|campagnes? (publicitaires?|de publicit[eé]|meta|facebook|instagram|google)|(ramener|apporter|amener|g[eé]n[eé]rer|trouver|fournir) (des|de nouveaux|plus de|de nombreux) (chantiers|clients|contrats|rendez-vous)|chantiers? (chaque|toutes les|par) semaines?|une seule entreprise (de votre|par)|rendez-vous qualifi|\bprospects?\b|apporteur d.affaires|acquisition (de )?clients?|montrer mes r[eé]sultats)/iu', $all, $m)) {
            return 'démarchage publicitaire (« ' . $m[0] . ' »)';
        }

        // Adresses e-mail
        $host = strtolower(preg_replace('/^www\./', '', (string) wp_parse_url(home_url(), PHP_URL_HOST)));
        foreach ($emails as $e) {
            if ($host && preg_match('/@(www\.)?' . preg_quote($host, '/') . '$/', $e)) {
                return 'adresse e-mail usurpant le domaine du site';
            }
            if (preg_match('/@[^@]*(strat[eé]g|marketing|digital|growth|leadgen|prospect|agence-?web|web-?agency|\bseo)/i', $e)) {
                return 'adresse e-mail d\'agence de démarchage';
            }
            if (preg_match('/\.(ru|su|cn|top|xyz|icu|click|buzz|work|loan|rest|cyou|sbs|site|online|website|agency|digital|marketing)$/', $e)) {
                return 'extension d\'adresse e-mail suspecte';
            }
        }

        return null;
    }

    /**
     * Liste commune LocalPlace (rules.json, partagée avec les sites Astro).
     * Score par mots-clés + listes noires ; bloqué au-delà du seuil.
     * Si la liste est injoignable, seules les règles intégrées s'appliquent.
     */
    public static function sharedVerdict(array $values)
    {
        $rules = self::rules();
        if (!$rules) {
            return null;
        }

        $home  = untrailingslashit(home_url());
        $clean = [];
        foreach ($values as $v) {
            $v = trim((string) $v);
            if ($v !== '' && strpos($v, $home) !== 0) {
                $clean[] = $v;
            }
        }
        $text = remove_accents(self::norm(implode(' ', $clean)));

        $score  = 0;
        $labels = [];
        foreach ((array) ($rules['keywords'] ?? []) as $k) {
            if (empty($k['re'])) {
                continue;
            }
            $flags = preg_replace('/[^imsux]/', '', (string) ($k['flags'] ?? 'i'));
            $re    = '~' . str_replace('~', '\~', $k['re']) . '~u' . $flags;
            if (@preg_match($re, $text) === 1) {
                $score   += (int) ($k['pts'] ?? 0);
                $labels[] = (string) ($k['label'] ?? '?');
            }
        }

        if (!empty($rules['linkPts']) && preg_match('~(https?://|www\.)~i', $text)) {
            $score   += (int) $rules['linkPts'];
            $labels[] = 'lien';
        }

        $digits = function ($s) {
            $d = preg_replace('/[^\d+]/', '', (string) $s);
            return preg_replace('/^(\+33|0033)/', '0', $d);
        };

        $bl = (array) ($rules['blocklist'] ?? []);
        foreach ($clean as $v) {
            if (is_email($v)) {
                $domain = strtolower(substr(strrchr($v, '@'), 1));
                foreach ((array) ($bl['emailDomains'] ?? []) as $d) {
                    $d = strtolower((string) $d);
                    if ($d !== '' && ($domain === $d || substr($domain, -strlen('.' . $d)) === '.' . $d)) {
                        $score   += (int) ($bl['pts'] ?? 10);
                        $labels[] = 'domaine bloqué';
                    }
                }
                continue;
            }
            $raw = preg_replace('/[^\d+]/', '', $v);
            if (strlen($raw) < 8 || strlen($raw) > 16 || preg_match('/[a-z]{3,}/i', $v)) {
                continue; // pas un numéro de téléphone
            }
            foreach ((array) ($bl['phones'] ?? []) as $p) {
                if ($digits($p) !== '' && $digits($p) === $digits($v)) {
                    $score   += (int) ($bl['pts'] ?? 10);
                    $labels[] = 'téléphone bloqué';
                }
            }
            foreach ((array) ($rules['phonePrefixes'] ?? []) as $p) {
                if ($p && (strpos($raw, $p) === 0 || strpos($raw, '00' . substr($p, 1)) === 0)) {
                    $score   += 3;
                    $labels[] = 'indicatif suspect';
                }
            }
        }

        if (!empty($rules['english']['words'])) {
            preg_match_all('/[a-z]+/', $text, $w);
            $words = array_flip($w[0]);
            $hits  = 0;
            foreach ((array) $rules['english']['words'] as $word) {
                $hits += isset($words[$word]) ? 1 : 0;
            }
            if ($hits >= (int) ($rules['english']['minHits'] ?? 4)) {
                $score   += (int) ($rules['english']['pts'] ?? 2);
                $labels[] = 'message en anglais';
            }
        }

        $threshold = (int) ($rules['threshold'] ?? 5);
        if ($score >= $threshold) {
            return 'liste commune ' . ($rules['version'] ?? '') . ', score ' . $score . ' (' . implode(', ', array_unique($labels)) . ')';
        }
        return null;
    }

    /** rules.json, en cache 1 h ; nouvel essai 10 min après un échec. */
    public static function rules($force = false)
    {
        if (!$force) {
            $cached = get_transient(self::RULES_KEY);
            if (is_array($cached)) {
                return $cached;
            }
            if (get_transient(self::RULES_FAIL)) {
                return null;
            }
        }
        $url = defined('LP_SPAM_RULES_URL') ? LP_SPAM_RULES_URL : self::RULES_URL;
        $res = wp_remote_get($url, ['timeout' => 4, 'headers' => ['Cache-Control' => 'no-cache']]);
        $data = is_wp_error($res) ? null : json_decode(wp_remote_retrieve_body($res), true);
        if (!is_array($data) || !isset($data['keywords']) || !is_array($data['keywords'])) {
            set_transient(self::RULES_FAIL, 1, 10 * MINUTE_IN_SECONDS);
            return null;
        }
        set_transient(self::RULES_KEY, $data, HOUR_IN_SECONDS);
        delete_transient(self::RULES_FAIL);
        return $data;
    }

    /* ------------------------------------------------------------------ */
    /*  Fluent Forms : fausse confirmation, rien n'est enregistré ni envoyé */
    /* ------------------------------------------------------------------ */
    public static function fluent($errors, $data, $form, $fields)
    {
        if (current_user_can('manage_options') || !empty($errors)) {
            return $errors;
        }
        $reason = self::verdict(self::flatten((array) $data));
        if (!$reason) {
            return $errors;
        }
        self::log($reason, (array) $data, 'Fluent Forms');

        $result = null;
        try {
            if (class_exists('\FluentForm\App\Services\Form\SubmissionHandlerService')) {
                $result = (new \FluentForm\App\Services\Form\SubmissionHandlerService())->getReturnData(0, $form, (array) $data);
            }
        } catch (\Throwable $e) {
            $result = null;
        }
        if (!is_array($result) || (empty($result['message']) && empty($result['redirectUrl']))) {
            $result = ['message' => 'Merci, votre demande a bien été envoyée.', 'action' => 'hide_form'];
        }
        wp_send_json_success(['insert_id' => 0, 'result' => $result, 'error' => ''], 200);
    }

    /* ------------------------------------------------------------------ */
    /*  Oxygen / Breakdance : aucune action exécutée, message de succès     */
    /* ------------------------------------------------------------------ */
    public static function breakdanceAction($canExecute, $action = null, $extra = [], $form = [], $settings = [])
    {
        if (!$canExecute || is_wp_error($canExecute) || current_user_can('manage_options')) {
            return $canExecute;
        }
        $values = [];
        foreach ((array) $form as $field) {
            if (is_array($field) && array_key_exists('value', $field)) {
                $values[] = $field['value'];
            }
        }
        $values = self::flatten($values);
        $key    = md5(implode("\n", $values));
        if (!array_key_exists($key, self::$bdVerdicts)) {
            self::$bdVerdicts[$key] = self::verdict($values);
            if (self::$bdVerdicts[$key]) {
                self::log(self::$bdVerdicts[$key], $values, 'Oxygen');
            }
        }
        return self::$bdVerdicts[$key] ? false : $canExecute;
    }

    /* ------------------------------------------------------------------ */
    /*  Formulaires maison envoyés à admin-post.php                         */
    /* ------------------------------------------------------------------ */
    public static function adminPost()
    {
        if (!isset($GLOBALS['pagenow']) || $GLOBALS['pagenow'] !== 'admin-post.php' || is_user_logged_in()) {
            return;
        }
        $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
        if (!preg_match('/devis|contact|form/', $action)) {
            return;
        }
        $data = [];
        foreach ($_POST as $k => $v) {
            if (preg_match('/nonce|jeton|token|_page$|referer|recaptcha|turnstile/i', (string) $k)) {
                continue;
            }
            $data[$k] = $v;
        }
        $reason = self::verdict(self::flatten(wp_unslash($data)));
        if ($reason) {
            self::log($reason, $data, 'formulaire maison (' . $action . ')');
            wp_safe_redirect(self::successUrl());
            exit;
        }
    }

    /** Page de remerciement du site si elle existe, sinon retour au formulaire avec le paramètre de succès. */
    private static function successUrl()
    {
        foreach (['merci', 'confirmation', 'demande-envoyee'] as $slug) {
            $page = get_page_by_path($slug);
            if ($page && $page->post_status === 'publish') {
                return get_permalink($page);
            }
        }
        $back = wp_get_referer() ?: home_url('/');
        $back = remove_query_arg(['erreur', 'devis', 'envoye'], strtok($back, '#'));
        return apply_filters('lp_antidemarchage_success_url', add_query_arg(['envoye' => '1', 'devis' => 'ok'], $back));
    }

    /* ------------------------------------------------------------------ */
    /*  Outils                                                              */
    /* ------------------------------------------------------------------ */
    public static function flatten(array $data)
    {
        $out = [];
        array_walk_recursive($data, function ($v, $k) use (&$out) {
            $k = (string) $k;
            if ($k !== '' && ($k[0] === '_' || preg_match('/nonce|referer|token|recaptcha|turnstile|^lp_(t|js)$|^item__/i', $k))) {
                return;
            }
            if (is_scalar($v)) {
                $out[] = (string) $v;
            }
        });
        return $out;
    }

    private static function norm($s)
    {
        $s = str_replace(['’', '‘', '`', '´'], "'", (string) $s);
        $s = str_replace(['–', '—'], '-', $s);
        $s = mb_strtolower($s, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    private static function log($reason, array $data, $source)
    {
        $flat = self::flatten($data);
        $mail = '';
        foreach ($flat as $v) {
            if (is_email(trim($v))) {
                $mail = trim($v);
                break;
            }
        }
        $log = get_option(self::LOG_OPTION, []);
        if (!is_array($log)) {
            $log = [];
        }
        array_unshift($log, [
            'date'    => current_time('mysql'),
            'source'  => $source,
            'raison'  => $reason,
            'email'   => mb_substr($mail, 0, 80),
            'extrait' => mb_substr(preg_replace('/\s+/u', ' ', implode(' | ', $flat)), 0, 200),
            'ip'      => isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '',
        ]);
        update_option(self::LOG_OPTION, array_slice($log, 0, 200), false);
    }

    public static function adminMenu()
    {
        add_management_page('Anti-démarchage', 'Anti-démarchage', 'manage_options', 'lp-anti-demarchage', [__CLASS__, 'adminPage']);
    }

    public static function adminPage()
    {
        $log   = get_option(self::LOG_OPTION, []);
        $rules = self::rules();
        echo '<div class="wrap"><h1>Anti-démarchage des formulaires</h1>';
        echo '<p>Version ' . esc_html(self::VERSION) . ' — liste commune : '
            . ($rules ? 'version ' . esc_html($rules['version'] ?? '?') . ', ' . count((array) $rules['keywords']) . ' règles' : '<strong>injoignable</strong> (règles intégrées seules)')
            . '. Le démarcheur voit une fausse confirmation : rien n\'est envoyé ni enregistré.</p>';
        echo '<p>Les 200 derniers envois bloqués (démarchage SEO, publicité Meta / Google Ads, agences, robots).</p>';
        if (!$log) {
            echo '<p><em>Aucun envoi bloqué pour l\'instant.</em></p></div>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Formulaire</th><th>Raison</th><th>E-mail</th><th>Extrait</th><th>IP</th></tr></thead><tbody>';
        foreach ($log as $r) {
            echo '<tr>';
            foreach (['date', 'source', 'raison', 'email', 'extrait', 'ip'] as $k) {
                echo '<td>' . esc_html($r[$k] ?? '') . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
}

LP_AntiDemarchage::init();

endif;
