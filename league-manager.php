<?php
/*
Plugin Name: Custom League Manager (Full + Match Detail)
Description: Gestión de ligas, equipos, jugadores y partidos. Fixture ida/vuelta, carga rápida de resultados (solo goles) y pantalla detallada por partido (amarillas, rojas, asistencias, minuto) con selección de jugador dinámica.
Version: 1.4
Author: ChatGPT
*/

if (!defined('ABSPATH')) exit;

/* --------------------------------------------------
 Helpers
---------------------------------------------------*/
function clm_tables(){
    global $wpdb;
    return (object)[
        'leagues' => $wpdb->prefix . 'clm_leagues',
        'teams'   => $wpdb->prefix . 'clm_teams',
        'players' => $wpdb->prefix . 'clm_players',
        'matches' => $wpdb->prefix . 'clm_matches',
        'stats'   => $wpdb->prefix . 'clm_match_stats',
    ];
}

function clm_notice($msg, $type='updated'){
    printf('<div class="%1$s"><p>%2$s</p></div>', esc_attr($type), wp_kses_post($msg));
}

/* --------------------------------------------------
 Activation: create tables and ensure columns
---------------------------------------------------*/
register_activation_hook(__FILE__, function(){
    global $wpdb;
    $t = clm_tables();
    $charset = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $sql = [];

    $sql[] = "CREATE TABLE {$t->leagues} (
        id MEDIUMINT(9) NOT NULL AUTO_INCREMENT,
        name VARCHAR(255) NOT NULL,
        PRIMARY KEY (id)
    ) $charset;";

    $sql[] = "CREATE TABLE {$t->teams} (
        id MEDIUMINT(9) NOT NULL AUTO_INCREMENT,
        league_id MEDIUMINT(9) NOT NULL,
        name VARCHAR(255) NOT NULL,
        PRIMARY KEY (id),
        KEY league_id (league_id)
    ) $charset;";

    $sql[] = "CREATE TABLE {$t->players} (
        id MEDIUMINT(9) NOT NULL AUTO_INCREMENT,
        team_id MEDIUMINT(9) NOT NULL,
        name VARCHAR(255) NOT NULL,
        PRIMARY KEY (id),
        KEY team_id (team_id)
    ) $charset;";

    $sql[] = "CREATE TABLE {$t->matches} (
        id MEDIUMINT(9) NOT NULL AUTO_INCREMENT,
        league_id MEDIUMINT(9) NOT NULL,
        home_team_id MEDIUMINT(9) NOT NULL,
        away_team_id MEDIUMINT(9) NOT NULL,
        match_date DATE NOT NULL,
        match_time TIME DEFAULT NULL,
        goals_home INT DEFAULT 0,
        goals_away INT DEFAULT 0,
        round_no INT DEFAULT 0,
        PRIMARY KEY (id),
        KEY league_id (league_id),
        KEY match_date (match_date)
    ) $charset;";

    // events/stats per player
    $sql[] = "CREATE TABLE {$t->stats} (
        id BIGINT(20) NOT NULL AUTO_INCREMENT,
        match_id MEDIUMINT(9) NOT NULL,
        team_id MEDIUMINT(9) NOT NULL,
        player_id MEDIUMINT(9) DEFAULT NULL,
        event_type VARCHAR(50) NOT NULL,
        minute SMALLINT(5) DEFAULT NULL,
        note VARCHAR(255) DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY match_id (match_id),
        KEY team_id (team_id),
        KEY player_id (player_id),
        KEY event_type (event_type)
    ) $charset;";

    foreach ($sql as $s) dbDelta($s);

    // ensure older installations have columns match_time and goals_* if missing
    $cols = $wpdb->get_col("SHOW COLUMNS FROM {$t->matches}", 0);
    if ($cols) {
        $need = [
            'match_time' => "ALTER TABLE {$t->matches} ADD COLUMN match_time TIME DEFAULT NULL AFTER match_date",
            'goals_home' => "ALTER TABLE {$t->matches} ADD COLUMN goals_home INT DEFAULT 0 AFTER match_time",
            'goals_away' => "ALTER TABLE {$t->matches} ADD COLUMN goals_away INT DEFAULT 0 AFTER goals_home",
        ];
        foreach ($need as $col => $sql_alter) {
            if (!in_array($col, $cols, true)) $wpdb->query($sql_alter);
        }
    }
});

/* --------------------------------------------------
 Admin menu
---------------------------------------------------*/
add_action('admin_menu', function(){
    add_menu_page('League Manager','League Manager','manage_options','clm_dashboard','clm_dashboard_page','dashicons-awards',6);
    add_submenu_page('clm_dashboard','Ligas','Ligas','manage_options','clm_leagues','clm_leagues_page');
    add_submenu_page('clm_dashboard','Equipos','Equipos','manage_options','clm_teams','clm_teams_page');
    add_submenu_page('clm_dashboard','Jugadores','Jugadores','manage_options','clm_players','clm_players_page');
    add_submenu_page('clm_dashboard','Partidos','Partidos','manage_options','clm_matches','clm_matches_page');
    add_submenu_page('clm_dashboard','Resultados del día','Resultados del día','manage_options','clm_daily','clm_daily_results_page');
    add_submenu_page('clm_dashboard','Generar fixture','Generar fixture','manage_options','clm_fixture','clm_generate_fixture_page');

    // hidden detail page
    add_submenu_page(null, 'Detalle de Partido', 'Detalle de Partido', 'manage_options', 'clm_match_detail', 'clm_match_detail_page');
});

/* --------------------------------------------------
 Dashboard
---------------------------------------------------*/
function clm_dashboard_page(){
    echo '<div class="wrap"><h1>League Manager</h1><p>Usá el menú para gestionar ligas, equipos, jugadores y partidos. Generá fixtures y cargá resultados.</p></div>';
}

/* ==================================================
 CRUD Ligas
==================================================*/
function clm_leagues_page(){
    global $wpdb; $t = clm_tables()->leagues;
    if (isset($_POST['new_league'])) {
        check_admin_referer('clm_league_nonce');
        $name = sanitize_text_field($_POST['league_name']);
        if ($name) { $wpdb->insert($t,['name'=>$name]); clm_notice('✅ Liga añadida'); }
    }
    $rows = $wpdb->get_results("SELECT * FROM $t ORDER BY name ASC");
    echo '<div class="wrap"><h1>Ligas</h1><form method="post">'.wp_nonce_field('clm_league_nonce').'<input type="text" name="league_name" required placeholder="Nombre de liga"> <button class="button button-primary" name="new_league">Añadir</button></form><hr>';
    if ($rows){ echo '<ul>'; foreach($rows as $r) echo '<li>'.esc_html($r->name).' (ID: '.intval($r->id).')</li>'; echo '</ul>'; } else echo '<p>No hay ligas.</p>';
    echo '</div>';
}

/* ==================================================
 CRUD Equipos
==================================================*/
function clm_teams_page(){
    global $wpdb;
    $t_leagues = clm_tables()->leagues;
    $t_teams = clm_tables()->teams;
    if (isset($_POST['new_team'])) {
        check_admin_referer('clm_team_nonce');
        $name = sanitize_text_field($_POST['team_name']);
        $league_id = intval($_POST['league_id']);
        if ($name && $league_id) { $wpdb->insert($t_teams,['name'=>$name,'league_id'=>$league_id]); clm_notice('✅ Equipo añadido'); }
    }
    $leagues = $wpdb->get_results("SELECT * FROM $t_leagues ORDER BY name");
    $teams = $wpdb->get_results("SELECT t.*, l.name league_name FROM $t_teams t LEFT JOIN $t_leagues l ON l.id=t.league_id ORDER BY l.name, t.name");
    echo '<div class="wrap"><h1>Equipos</h1><form method="post">'.wp_nonce_field('clm_team_nonce').'<select name="league_id">';
    foreach($leagues as $l) echo '<option value="'.intval($l->id).'">'.esc_html($l->name).'</option>';
    echo '</select> <input type="text" name="team_name" required placeholder="Nombre del equipo"> <button class="button button-primary" name="new_team">Añadir</button></form><hr>';
    if ($teams){ echo '<ul>'; foreach($teams as $t) echo '<li>'.esc_html($t->name).' <em>('.esc_html($t->league_name).')</em> (ID: '.intval($t->id).')</li>'; echo '</ul>'; } else echo '<p>No hay equipos.</p>';
    echo '</div>';
}

/* ==================================================
 CRUD Jugadores
==================================================*/
function clm_players_page(){
    global $wpdb;
    $t_teams = clm_tables()->teams;
    $t_players = clm_tables()->players;
    if (isset($_POST['new_player'])) {
        check_admin_referer('clm_player_nonce');
        $name = sanitize_text_field($_POST['player_name']);
        $team_id = intval($_POST['team_id']);
        if ($name && $team_id) { $wpdb->insert($t_players,['name'=>$name,'team_id'=>$team_id]); clm_notice('✅ Jugador añadido'); }
    }
    $teams = $wpdb->get_results("SELECT * FROM $t_teams ORDER BY name");
    $players = $wpdb->get_results("SELECT p.*, t.name team_name FROM $t_players p LEFT JOIN $t_teams t ON t.id=p.team_id ORDER BY t.name, p.name");
    echo '<div class="wrap"><h1>Jugadores</h1><form method="post">'.wp_nonce_field('clm_player_nonce').'<select name="team_id">';
    foreach($teams as $t) echo '<option value="'.intval($t->id).'">'.esc_html($t->name).'</option>';
    echo '</select> <input type="text" name="player_name" required placeholder="Nombre del jugador"> <button class="button button-primary" name="new_player">Añadir</button></form><hr>';
    if ($players){ echo '<ul>'; foreach($players as $p) echo '<li>'.esc_html($p->name).' <em>('.esc_html($p->team_name).')</em></li>'; echo '</ul>'; } else echo '<p>No hay jugadores.</p>';
    echo '</div>';
}

/* ==================================================
 Partidos: listado + creación + carga rápida (solo goles)
==================================================*/
function clm_matches_page(){
    global $wpdb;
    $t = clm_tables();
    $tl = $t->leagues; $tt = $t->teams; $tm = $t->matches;

    // crear partido manual
    if (isset($_POST['new_match'])) {
        check_admin_referer('clm_match_nonce');
        $league_id = intval($_POST['league_id']);
        $home = intval($_POST['home_team_id']);
        $away = intval($_POST['away_team_id']);
        if ($home === $away) clm_notice('Local y visitante no pueden ser iguales','error');
        else {
            $wpdb->insert($tm, [
                'league_id'=>$league_id,
                'home_team_id'=>$home,
                'away_team_id'=>$away,
                'match_date'=>sanitize_text_field($_POST['match_date']),
                'match_time'=>sanitize_text_field($_POST['match_time']),
                'round_no'=>intval($_POST['round_no'])
            ]);
            clm_notice('✅ Partido añadido');
        }
    }

    // guardar resultados RAPIDO (solo goles)
    if (isset($_POST['save_results']) && !empty($_POST['match_results'])) {
        check_admin_referer('clm_results_nonce');
        foreach($_POST['match_results'] as $id => $r){
            $wpdb->update($tm, [
                'goals_home'=>intval($r['home']),
                'goals_away'=>intval($r['away'])
            ], ['id'=>intval($id)], ['%d','%d'], ['%d']);
        }
        clm_notice('✅ Resultados (goles) guardados');
    }

    $leagues = $wpdb->get_results("SELECT * FROM $tl ORDER BY name");
    $teams = $wpdb->get_results("SELECT * FROM $tt ORDER BY name");
    $matches = $wpdb->get_results("
        SELECT m.*, lh.name home_name, la.name away_name, l.name league_name
        FROM $tm m
        LEFT JOIN $tt lh ON lh.id=m.home_team_id
        LEFT JOIN $tt la ON la.id=m.away_team_id
        LEFT JOIN $tl l  ON l.id=m.league_id
        ORDER BY m.match_date, m.match_time, m.id
    ");

    echo '<div class="wrap"><h1>Partidos</h1>
    <form method="post">'.wp_nonce_field('clm_match_nonce').'
      <select name="league_id" required>';
    foreach($leagues as $l) echo '<option value="'.intval($l->id).'">'.esc_html($l->name).'</option>';
    echo '</select>
      <select name="home_team_id" required>'; foreach($teams as $t) echo '<option value="'.intval($t->id).'">'.esc_html($t->name).'</option>'; echo '</select> vs
      <select name="away_team_id" required>'; foreach($teams as $t) echo '<option value="'.intval($t->id).'">'.esc_html($t->name).'</option>'; echo '</select>
      Fecha <input type="date" name="match_date" required>
      Hora <input type="time" name="match_time">
      Ronda <input type="number" name="round_no" value="0" style="width:80px">
      <button class="button button-primary" name="new_match">Añadir partido</button>
    </form><hr>';

    // tabla con campos Goles local / Goles visitante + botón Detalle
    echo '<form method="post">'.wp_nonce_field('clm_results_nonce').'
    <table class="widefat striped">
      <thead><tr><th>Fecha</th><th>Hora</th><th>Partido</th><th>G Local</th><th>G Visit</th><th>Detalle</th></tr></thead><tbody>';
    if ($matches){
        foreach($matches as $m){
            $detail = admin_url('admin.php?page=clm_match_detail&match_id='.$m->id);
            echo '<tr>
                <td>'.esc_html($m->match_date).'</td>
                <td>'.esc_html($m->match_time ? substr($m->match_time,0,5) : '').'</td>
                <td>'.esc_html($m->home_name.' vs '.$m->away_name.' ('. $m->league_name .')').'</td>
                <td><input type="number" name="match_results['.$m->id.'][home]" value="'.intval($m->goals_home).'" style="width:60px"></td>
                <td><input type="number" name="match_results['.$m->id.'][away]" value="'.intval($m->goals_away).'" style="width:60px"></td>
                <td><a class="button" href="'.esc_url($detail).'">Detalle</a></td>
            </tr>';
        }
    } else {
        echo '<tr><td colspan="6">No hay partidos.</td></tr>';
    }
    echo '</tbody></table><p><button class="button button-primary" name="save_results">Guardar resultados</button></p></form></div>';
}

/* ==================================================
 Resultados del día (solo goles)
==================================================*/
function clm_daily_results_page(){
    global $wpdb;
    $t = clm_tables();
    $tm = $t->matches; $tt = $t->teams;
    $today = current_time('Y-m-d');

    if (isset($_POST['save_daily']) && !empty($_POST['res'])) {
        check_admin_referer('clm_daily_nonce');
        foreach($_POST['res'] as $id=>$r){
            $wpdb->update($tm, ['goals_home'=>intval($r['h']),'goals_away'=>intval($r['a'])], ['id'=>intval($id)]);
        }
        clm_notice('✅ Resultados del día guardados');
    }

    $rows = $wpdb->get_results($wpdb->prepare("
        SELECT m.*, th.name home_name, ta.name away_name
        FROM $tm m
        LEFT JOIN $tt th ON th.id=m.home_team_id
        LEFT JOIN $tt ta ON ta.id=m.away_team_id
        WHERE m.match_date = %s
        ORDER BY m.match_time, m.id
    ", $today));

    echo '<div class="wrap"><h1>Resultados del día</h1><p>Fecha: <strong>'.esc_html(date_i18n('d/m/Y', strtotime($today))).'</strong></p>';
    if ($rows){
        echo '<form method="post">'.wp_nonce_field('clm_daily_nonce').'
        <table class="widefat striped"><thead><tr><th>Hora</th><th>Partido</th><th>G Local</th><th>G Visit</th><th>Detalle</th></tr></thead><tbody>';
        foreach($rows as $m){
            $detail = admin_url('admin.php?page=clm_match_detail&match_id='.$m->id);
            echo '<tr>
                <td>'.esc_html($m->match_time ? substr($m->match_time,0,5) : '').'</td>
                <td>'.esc_html($m->home_name.' vs '.$m->away_name).'</td>
                <td><input type="number" name="res['.$m->id.'][h]" value="'.intval($m->goals_home).'" style="width:60px"></td>
                <td><input type="number" name="res['.$m->id.'][a]" value="'.intval($m->goals_away).'" style="width:60px"></td>
                <td><a class="button" href="'.esc_url($detail).'">Detalle</a></td>
            </tr>';
        }
        echo '</tbody></table><p><button class="button button-primary" name="save_daily">Guardar resultados</button></p></form>';
    } else {
        echo '<p>No hay partidos para hoy.</p>';
    }
    echo '</div>';
}

/* ==================================================
 Fixture generator (round-robin) ida y vuelta
==================================================*/
function clm_generate_fixture_page(){
    global $wpdb;
    $t = clm_tables();
    $tl = $t->leagues; $tt = $t->teams; $tm = $t->matches;

    if (isset($_POST['gen_fixture'])) {
        check_admin_referer('clm_fixture_nonce');
        $league_id = intval($_POST['league_id']);
        $start = sanitize_text_field($_POST['start_date']);
        $time = sanitize_text_field($_POST['start_time']);
        $interval = max(1,intval($_POST['interval_min']));
        $weekday = sanitize_text_field($_POST['weekday']);

        $teams = $wpdb->get_results($wpdb->prepare("SELECT * FROM $tt WHERE league_id=%d ORDER BY name", $league_id));
        if (count($teams) < 2) { clm_notice('Necesitás al menos 2 equipos en la liga','error'); }
        else {
            $ids = array_map(function($r){return intval($r->id);}, $teams);
            if (count($ids) %2 === 1) $ids[] = 0;
            $n = count($ids);
            $rounds = $n - 1;
            $half = $n / 2;
            $date = new DateTime($start);
            $wmap=['sunday'=>0,'monday'=>1,'tuesday'=>2,'wednesday'=>3,'thursday'=>4,'friday'=>5,'saturday'=>6];
            while ((int)$date->format('w') !== $wmap[$weekday]) $date->modify('+1 day');
            $created = []; $generated=0;

            $ids_round = $ids;
            for($r=1;$r<=$rounds;$r++){
                $slot = strtotime($date->format('Y-m-d').' '.$time);
                for($i=0;$i<$half;$i++){
                    $home = $ids_round[$i];
                    $away = $ids_round[$n-1-$i];
                    if ($home && $away){
                        $ok = $wpdb->insert($tm, [
                            'league_id'=>$league_id,
                            'home_team_id'=>$home,
                            'away_team_id'=>$away,
                            'match_date'=>$date->format('Y-m-d'),
                            'match_time'=>date('H:i:s',$slot),
                            'round_no'=>$r
                        ]);
                        if ($ok !== false){ $generated++; $created[]=['date'=>$date->format('Y-m-d'),'time'=>date('H:i:s',$slot),'home'=>$home,'away'=>$away,'round'=>$r]; }
                        $slot = strtotime("+{$interval} minutes",$slot);
                    }
                }
                // rotate
                $pivot = $ids_round; $first = array_shift($pivot); $last = array_pop($pivot);
                $ids_round = array_merge([$first], [$last], $pivot);
                $date->modify('+7 day');
            }

            // reverse
            foreach($created as $cm){
                $orig = new DateTime($cm['date']); $orig->modify('+'.($rounds*7).' day');
                $wpdb->insert($tm, [
                    'league_id'=>$league_id,
                    'home_team_id'=>$cm['away'],
                    'away_team_id'=>$cm['home'],
                    'match_date'=>$orig->format('Y-m-d'),
                    'match_time'=>$cm['time'],
                    'round_no'=>$cm['round'] + $rounds
                ]);
                $generated++;
            }

            clm_notice('✅ Fixture generado (ida y vuelta). Se crearon '.$generated.' partidos.');
        }
    }

    $leagues = $wpdb->get_results("SELECT * FROM $tl ORDER BY name");
    echo '<div class="wrap"><h1>Generar fixture (ida y vuelta)</h1>
    <form method="post">'.wp_nonce_field('clm_fixture_nonce').'
      <p><label>Liga: <select name="league_id" required>';
    foreach($leagues as $l) echo '<option value="'.intval($l->id).'">'.esc_html($l->name).'</option>';
    echo '</select></label></p>
      <p><label>Fecha inicio: <input type="date" name="start_date" required></label></p>
      <p><label>Hora primer partido: <input type="time" name="start_time" required value="15:00"></label></p>
      <p><label>Intervalo (min): <input type="number" name="interval_min" value="50" min="1" required></label></p>
      <p><label>Día de la semana: <select name="weekday" required>
        <option value="monday">Lunes</option><option value="tuesday">Martes</option>
        <option value="wednesday">Miércoles</option><option value="thursday">Jueves</option>
        <option value="friday">Viernes</option><option value="saturday">Sábado</option>
        <option value="sunday">Domingo</option>
      </select></label></p>
      <p><button class="button button-primary" name="gen_fixture">Generar fixture</button></p>
    </form></div>';
}

/* ==================================================
 Match detail page: add events with dynamic player dropdown
 - Only show player dropdown when selecting team
 - Edit date/time of match
 - Add / Delete events
==================================================*/
add_action('admin_enqueue_scripts', function($hook){
    if (strpos($hook, 'clm_match_detail') === false) return;
    wp_enqueue_script('clm-admin-js', plugin_dir_url(__FILE__) . 'clm-admin.js', ['jquery'], false, true);
    wp_localize_script('clm-admin-js','CLMajax', array('ajax_url' => admin_url('admin-ajax.php')));
    // inline fallback if file not available
    $inline = <<<JS
jQuery(function($){
  // when team select changes, fetch players
  $(document).on('change','select.clm-team-select', function(){
    var sel = $(this);
    var team = sel.val();
    var playerSel = sel.closest('tr').find('select.clm-player-select');
    if(!team){ playerSel.html('<option value=\"\">—</option>'); return; }
    $.post(CLMajax.ajax_url, {action:'clm_get_players', team_id: team}, function(resp){
      if(resp.success){
        var html = '<option value=\"\">—</option>';
        $.each(resp.data, function(i,p){ html += '<option value=\"'+p.id+'\">'+p.name+'</option>'; });
        playerSel.html(html);
      } else {
        playerSel.html('<option value=\"\">—</option>');
      }
    });
  });
});
JS;
    wp_add_inline_script('clm-admin-js', $inline);
});

/* AJAX: return players for team */
add_action('wp_ajax_clm_get_players', function(){
    global $wpdb;
    $team_id = isset($_POST['team_id']) ? intval($_POST['team_id']) : 0;
    $t = clm_tables();
    if (!$team_id) wp_send_json_error('no team');
    $rows = $wpdb->get_results($wpdb->prepare("SELECT id, name FROM {$t->players} WHERE team_id=%d ORDER BY name", $team_id));
    $out = [];
    foreach($rows as $r) $out[] = ['id'=>intval($r->id),'name'=>$r->name];
    wp_send_json_success($out);
});

/* Match detail page */
function clm_match_detail_page(){
    global $wpdb;
    $t = clm_tables();
    $match_id = isset($_GET['match_id']) ? intval($_GET['match_id']) : 0;
    echo '<div class="wrap"><h1>Detalle de partido</h1>';
    if (!$match_id){ echo '<p>Accedé desde la lista de Partidos (botón Detalle).</p></div>'; return; }

    // update date/time
    if (isset($_POST['clm_update_datetime'])) {
        check_admin_referer('clm_detail_nonce');
        $date = sanitize_text_field($_POST['match_date']);
        $time = sanitize_text_field($_POST['match_time']);
        $wpdb->update($t->matches, ['match_date'=>$date,'match_time'=>$time], ['id'=>$match_id]);
        clm_notice('✅ Fecha y hora actualizadas');
    }

    // add events
    if (isset($_POST['clm_add_events'])) {
        check_admin_referer('clm_detail_nonce');
        $types = $_POST['event_type'] ?? [];
        $teams = $_POST['event_team'] ?? [];
        $players = $_POST['event_player'] ?? [];
        $mins = $_POST['event_minute'] ?? [];
        $notes = $_POST['event_note'] ?? [];
        for($i=0;$i<count($types);$i++){
            $type = sanitize_text_field($types[$i]);
            $team_id = intval($teams[$i] ?? 0);
            if (!$type || !$team_id) continue;
            $player_id = intval($players[$i] ?? 0) ?: null;
            $minute = $mins[$i] !== '' ? intval($mins[$i]) : null;
            $note = sanitize_text_field($notes[$i] ?? '');
            $wpdb->insert($t->stats, [
                'match_id'=>$match_id,
                'team_id'=>$team_id,
                'player_id'=>$player_id,
                'event_type'=>$type,
                'minute'=>$minute,
                'note'=>$note
            ]);
        }
        clm_notice('✅ Eventos añadidos');
    }

    // delete event
    if (isset($_POST['clm_delete_event']) && !empty($_POST['event_id'])) {
        check_admin_referer('clm_detail_nonce');
        $eid = intval($_POST['event_id']);
        $wpdb->delete($t->stats, ['id'=>$eid,'match_id'=>$match_id]);
        clm_notice('🗑️ Evento eliminado');
    }

    // fetch match
    $match = $wpdb->get_row($wpdb->prepare("
        SELECT m.*, th.name home_name, ta.name away_name
        FROM {$t->matches} m
        LEFT JOIN {$t->teams} th ON th.id = m.home_team_id
        LEFT JOIN {$t->teams} ta ON ta.id = m.away_team_id
        WHERE m.id=%d
    ", $match_id));
    if (!$match){ echo '<p>Partido no encontrado.</p></div>'; return; }

    echo '<p><strong>'.esc_html($match->home_name).' vs '.esc_html($match->away_name).'</strong> — ID: '.intval($match->id).'</p>';

    // Date/time form
    echo '<h2>Editar fecha y hora</h2><form method="post">'.wp_nonce_field('clm_detail_nonce').'
      <label>Fecha: <input type="date" name="match_date" value="'.esc_attr($match->match_date).'"></label>
      <label style="margin-left:15px">Hora: <input type="time" name="match_time" value="'.esc_attr($match->match_time ? substr($match->match_time,0,5) : '').'"></label>
      <p><button class="button button-primary" name="clm_update_datetime">Actualizar</button> <a class="button" href="'.esc_url(admin_url('admin.php?page=clm_matches')).'">Volver a Partidos</a></p>
    </form>';

    // Add events form (10 rows)
    echo '<h2>Añadir eventos</h2><form method="post">'.wp_nonce_field('clm_detail_nonce').'
    <table class="widefat striped"><thead><tr><th>Tipo</th><th>Equipo</th><th>Jugador</th><th>Min</th><th>Nota</th></tr></thead><tbody>';
    for($i=0;$i<10;$i++){
        echo '<tr>
            <td>
                <select name="event_type[]">
                  <option value="">—</option>
                  <option value="goal">Gol</option>
                  <option value="assist">Asistencia</option>
                  <option value="yellow">Amarilla</option>
                  <option value="red">Roja</option>
                  <option value="own_goal">Gol en contra</option>
                  <option value="penalty">Penal</option>
                </select>
            </td>
            <td>
                <select name="event_team[]" class="clm-team-select">
                  <option value="">—</option>
                  <option value="'.intval($match->home_team_id).'">'.esc_html($match->home_name).'</option>
                  <option value="'.intval($match->away_team_id).'">'.esc_html($match->away_name).'</option>
                </select>
            </td>
            <td>
                <select name="event_player[]" class="clm-player-select">
                  <option value="">—</option>
                </select>
            </td>
            <td><input type="number" name="event_minute[]" min="0" max="130" style="width:80px"></td>
            <td><input type="text" name="event_note[]" style="width:100%"></td>
        </tr>';
    }
    echo '</tbody></table><p><button class="button button-primary" name="clm_add_events">Guardar eventos</button></p></form>';

    // Existing events table
    $events = $wpdb->get_results($wpdb->prepare("
        SELECT s.*, p.name player_name, tm.name team_name
        FROM {$t->stats} s
        LEFT JOIN {$t->players} p ON p.id = s.player_id
        LEFT JOIN {$t->teams} tm ON tm.id = s.team_id
        WHERE s.match_id=%d
        ORDER BY s.minute IS NULL, s.minute ASC, s.id ASC
    ", $match_id));

    echo '<h2>Eventos cargados</h2>';
    if ($events){
        echo '<table class="widefat striped"><thead><tr><th>#</th><th>Min</th><th>Equipo</th><th>Jugador</th><th>Tipo</th><th>Nota</th><th>Acción</th></tr></thead><tbody>';
        foreach($events as $e){
            echo '<tr>
                <td>'.intval($e->id).'</td>
                <td>'.($e->minute !== null ? intval($e->minute) : '—').'</td>
                <td>'.esc_html($e->team_name ?: '').'</td>
                <td>'.esc_html($e->player_name ?: '—').'</td>
                <td>'.esc_html($e->event_type).'</td>
                <td>'.esc_html($e->note).'</td>
                <td><form method="post" style="display:inline">'.wp_nonce_field('clm_detail_nonce').'<input type="hidden" name="event_id" value="'.intval($e->id).'"><button class="button-link-delete" name="clm_delete_event" onclick="return confirm(\'¿Eliminar evento?\')">Eliminar</button></form></td>
            </tr>';
        }
        echo '</tbody></table>';
    } else {
        echo '<p>No hay eventos cargados.</p>';
    }

    echo '</div>';
}

/* ==================================================
 Shortcodes: fixture and table (unchanged)
==================================================*/
add_shortcode('clm_fixture', function($atts){
    global $wpdb;
    $a = shortcode_atts(['liga'=>0], $atts);
    $t = clm_tables();
    $rows = $wpdb->get_results($wpdb->prepare("
        SELECT m.*, th.name home_name, ta.name away_name
        FROM {$t->matches} m
        LEFT JOIN {$t->teams} th ON th.id=m.home_team_id
        LEFT JOIN {$t->teams} ta ON ta.id=m.away_team_id
        WHERE m.league_id=%d
        ORDER BY m.match_date, m.match_time, m.id
    ", $a['liga']));
    if (!$rows) return '<p>No hay partidos.</p>';
    $out = '<table class="clm-fixture"><thead><tr><th>Fecha</th><th>Hora</th><th>Partido</th><th>Resultado</th></tr></thead><tbody>';
    foreach($rows as $m){
        $score = (intval($m->goals_home) || intval($m->goals_away)) ? intval($m->goals_home).' - '.intval($m->goals_away) : '—';
        $out .= '<tr><td>'.esc_html(date_i18n('d/m/Y', strtotime($m->match_date))).'</td><td>'.esc_html($m->match_time ? substr($m->match_time,0,5) : '').'</td><td>'.esc_html($m->home_name.' vs '.$m->away_name).'</td><td>'.$score.'</td></tr>';
    }
    return $out.'</tbody></table>';
});

add_shortcode('clm_table', function($atts){
    global $wpdb;
    $a = shortcode_atts(['liga'=>0], $atts);
    $t = clm_tables();
    $teams = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t->teams} WHERE league_id=%d",$a['liga']));
    if (!$teams) return '<p>Sin equipos.</p>';
    $table=[]; foreach($teams as $tm){ $table[$tm->id]=['name'=>$tm->name,'P'=>0,'W'=>0,'D'=>0,'L'=>0,'GF'=>0,'GA'=>0,'GD'=>0,'PTS'=>0]; }
    $matches = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t->matches} WHERE league_id=%d",$a['liga']));
    foreach($matches as $m){
        $h=$m->home_team_id; $a2=$m->away_team_id; $gh=intval($m->goals_home); $ga=intval($m->goals_away);
        if (!isset($table[$h]) || !isset($table[$a2])) continue;
        $table[$h]['P']++; $table[$a2]['P']++;
        $table[$h]['GF']+=$gh; $table[$h]['GA']+=$ga;
        $table[$a2]['GF']+=$ga; $table[$a2]['GA']+=$gh;
        if ($gh>$ga){ $table[$h]['W']++; $table[$a2]['L']++; $table[$h]['PTS']+=3; }
        elseif ($gh<$ga){ $table[$a2]['W']++; $table[$h]['L']++; $table[$a2]['PTS']+=3; }
        else { $table[$h]['D']++; $table[$a2]['D']++; $table[$h]['PTS']++; $table[$a2]['PTS']++; }
    }
    foreach($table as &$r){ $r['GD']=$r['GF']-$r['GA']; }
    uasort($table, function($x,$y){ if ($x['PTS']===$y['PTS']) { if ($x['GD']===$y['GD']) return $y['GF']<=>$x['GF']; return $y['GD']<=>$x['GD']; } return $y['PTS']<=>$x['PTS']; });
    $out='<table class="clm-tabla"><thead><tr><th>#</th><th>Equipo</th><th>PJ</th><th>G</th><th>E</th><th>P</th><th>GF</th><th>GA</th><th>DG</th><th>Pts</th></tr></thead><tbody>';
    $pos=1; foreach($table as $row){ $out.='<tr><td>'.$pos++.'</td><td>'.esc_html($row['name']).'</td><td>'.$row['P'].'</td><td>'.$row['W'].'</td><td>'.$row['D'].'</td><td>'.$row['L'].'</td><td>'.$row['GF'].'</td><td>'.$row['GA'].'</td><td>'.$row['GD'].'</td><td><strong>'.$row['PTS'].'</strong></td></tr>'; }
    return $out.'</tbody></table>';
});

/* End of plugin */
