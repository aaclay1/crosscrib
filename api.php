<?php
// Cross Crib Online — game API
// All requests: POST JSON to api.php?action=...
// Server is authoritative and holds both hands — a player only ever
// receives their OWN hand contents; the opponent's cards never leave the DB.

header('Content-Type: application/json');
// Turn any crash into a readable JSON error instead of a blank 500 page.
set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode(['error' => 'Server error: ' . get_class($e) . ': ' . $e->getMessage()]);
});
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
        echo json_encode(['error' => 'Server error: ' . $err['message']]);
    }
});
require_once __DIR__ . '/config.php';

$RANK_ORDER = ['A'=>1,'2'=>2,'3'=>3,'4'=>4,'5'=>5,'6'=>6,'7'=>7,'8'=>8,'9'=>9,'10'=>10,'J'=>11,'Q'=>12,'K'=>13];
$RANK_FACE  = ['A'=>1,'2'=>2,'3'=>3,'4'=>4,'5'=>5,'6'=>6,'7'=>7,'8'=>8,'9'=>9,'10'=>10,'J'=>10,'Q'=>10,'K'=>10];
$RANKS = array_keys($RANK_ORDER);
$SUITS = ['H','D','C','S'];
const WIN_TARGET = 31;

function json_input() {
    $raw = file_get_contents('php://input');
    return json_decode($raw, true) ?: [];
}
function respond($data) { echo json_encode($data); exit; }
function fail($msg) { http_response_code(400); respond(['error' => $msg]); }

function make_deck() {
    global $RANKS, $SUITS;
    $deck = [];
    foreach ($SUITS as $s) foreach ($RANKS as $r) $deck[] = $r . $s;
    shuffle($deck);
    return $deck;
}
function room_code() {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 5; $i++) $code .= $chars[random_int(0, strlen($chars) - 1)];
    return $code;
}
function clean_name($n, $slot) {
    $n = trim(preg_replace('/[^\p{L}\p{N} .\'-]/u', '', (string)$n));
    $n = mb_substr($n, 0, 20);
    return $n !== '' ? $n : 'Player ' . $slot;
}
function token() { return bin2hex(random_bytes(12)); }

function parse_card($str) {
    $suit = substr($str, -1);
    $rank = substr($str, 0, -1);
    global $RANK_ORDER, $RANK_FACE;
    return ['raw'=>$str, 'rank'=>$rank, 'suit'=>$suit, 'ordinal'=>$RANK_ORDER[$rank], 'face'=>$RANK_FACE[$rank]];
}

// ---------- Scoring engine (mirrors the web calculator, plus crib-flush rule) ----------
function get_subsets($arr) {
    $subsets = []; $n = count($arr);
    for ($mask = 1; $mask < (1 << $n); $mask++) {
        $subset = [];
        for ($i = 0; $i < $n; $i++) if ($mask & (1 << $i)) $subset[] = $arr[$i];
        $subsets[] = $subset;
    }
    return $subsets;
}
function score_fifteens($cards) {
    $pts = 0;
    foreach (get_subsets($cards) as $subset) {
        if (count($subset) < 2) continue;
        $sum = array_sum(array_map(fn($c) => $c['face'], $subset));
        if ($sum === 15) $pts += 2;
    }
    return $pts;
}
function score_pairs($cards) {
    $pts = 0; $n = count($cards);
    for ($i = 0; $i < $n; $i++) for ($j = $i + 1; $j < $n; $j++)
        if ($cards[$i]['rank'] === $cards[$j]['rank']) $pts += 2;
    return $pts;
}
function score_runs($cards) {
    $counts = [];
    foreach ($cards as $c) $counts[$c['ordinal']] = ($counts[$c['ordinal']] ?? 0) + 1;
    $uniq = array_keys($counts); sort($uniq);
    $bestStart = -1; $bestLen = 0; $curStart = 0;
    for ($i = 0; $i < count($uniq); $i++) {
        if ($i > 0 && $uniq[$i] === $uniq[$i-1] + 1) { /* extends */ } else { $curStart = $i; }
        $curLen = $i - $curStart + 1;
        if ($curLen > $bestLen) { $bestLen = $curLen; $bestStart = $curStart; }
    }
    if ($bestLen < 3) return 0;
    $mult = 1;
    for ($i = $bestStart; $i < $bestStart + $bestLen; $i++) $mult *= $counts[$uniq[$i]];
    return $bestLen * $mult;
}
function score_flush($cards, $isCrib) {
    $counts = [];
    foreach ($cards as $c) $counts[$c['suit']] = ($counts[$c['suit']] ?? 0) + 1;
    $max = max($counts);
    if ($max === 5) return 5;
    if ($max === 4 && !$isCrib) return 4; // 4-card flush does not count in the crib
    return 0;
}
// Describes a 4/5-card flush in a hand for sound effects only (no scoring effect).
// "Royal" = five cards of one suit that are exactly 10, J, Q, K, A.
function flush_info($cardStrs, $isCrib) {
    if (count($cardStrs) !== 5) return null;
    $cards = array_map('parse_card', $cardStrs);
    $counts = [];
    foreach ($cards as $c) $counts[$c['suit']] = ($counts[$c['suit']] ?? 0) + 1;
    $max = max($counts);
    if ($max === 5) {
        $ranks = array_map(function ($c) { return $c['rank']; }, $cards);
        sort($ranks);
        $royal = ($ranks === ['10', 'A', 'J', 'K', 'Q']);
        return ['count' => 5, 'royal' => $royal];
    }
    if ($max === 4 && !$isCrib) return ['count' => 4, 'royal' => false];
    return null;
}
// $skipIndex: index of the cut/starter card within $cards, excluded from being the nobs jack itself
function score_nobs($cards, $cribCard, $skipIndex = -1) {
    if (!$cribCard) return 0;
    foreach ($cards as $i => $c) {
        if ($i === $skipIndex) continue;
        if ($c['rank'] === 'J' && $c['suit'] === $cribCard['suit']) return 1;
    }
    return 0;
}
function score_hand($cardStrs, $cribCardStr, $isCrib = false, $cutIndexInHand = -1, $eligibleForNobs = true) {
    if (count($cardStrs) !== 5) return null;
    $cards = array_map('parse_card', $cardStrs);
    $cribCard = $cribCardStr ? parse_card($cribCardStr) : null;
    $nobs = $eligibleForNobs ? score_nobs($cards, $cribCard, $cutIndexInHand) : 0;
    return score_fifteens($cards) + score_pairs($cards) + score_runs($cards) +
           score_flush($cards, $isCrib) + $nobs;
}

function discard_target($numPlayers, $p) {
    if ($numPlayers === 6) return 0; // no crib in 6-player mode — nobody discards
    if ($numPlayers === 4) return 1; // every player owes exactly 1 in true 4-player mode
    if ($p === 1) return 2; // individual/dealer-side always owes 2 (2p and 3p)
    return ($numPlayers === 3) ? 1 : 2; // team member in 3p owes 1; player 2 in 2p owes 2
}
function hand_size($numPlayers, $p) {
    if ($numPlayers === 6) return 4;
    if ($numPlayers === 4) return 7;
    if ($p === 1) return 14;
    return ($numPlayers === 3) ? 7 : 14;
}
function uses_crib($numPlayers) {
    return $numPlayers !== 6;
}
// Which side (diamond/circle) a player belongs to, for scoring attribution
// and role display. In 4-player mode, seats 1&3 are Diamond, 2&4 are Circle
// (partners sit across from each other, alternating around the table).
// 6-player follows the same alternating-seat pattern across 3-a-side teams.
function player_side($numPlayers, $p) {
    if ($numPlayers === 4) return ($p === 1 || $p === 3) ? 'diamond' : 'circle';
    if ($numPlayers === 6) return ($p % 2 === 1) ? 'diamond' : 'circle'; // 1,3,5 vs 2,4,6
    return $p === 1 ? 'diamond' : 'circle';
}

function player_has_cards($g, $p) {
    $hand = json_decode($g['hand' . $p], true);
    if ($hand === null) return false;
    return ($g['hand' . $p . '_pos'] < count($hand)) || $g['pending' . $p];
}
// Decide whose turn comes next, skipping a player who has genuinely run out
// of cards to flip and has nothing pending — otherwise the turn would bounce
// to a player who can neither flip nor place, freezing the game.
// Returns [nextPlayer, newNextTeamSlot] — the second value only matters in 3p mode.
function next_turn($g, $me) {
    $numPlayers = (int)($g['num_players'] ?? 2);
    if ($numPlayers === 2) {
        $other = 3 - $me;
        if (player_has_cards($g, $other)) return [$other, $g['next_team_slot'] ?? 2];
        if (player_has_cards($g, $me)) return [$me, $g['next_team_slot'] ?? 2];
        return [$other, $g['next_team_slot'] ?? 2];
    }
    if ($numPlayers === 4 || $numPlayers === 6) {
        // Simple round-robin around the table, skipping anyone empty-handed.
        $order = range(1, $numPlayers);
        $idx = array_search($me, $order);
        for ($i = 1; $i <= $numPlayers; $i++) {
            $cand = $order[($idx + $i) % $numPlayers];
            if (player_has_cards($g, $cand)) return [$cand, $g['next_team_slot'] ?? 2];
        }
        return [$me, $g['next_team_slot'] ?? 2]; // everyone empty — board should be full
    }
    // 3-player: individual (1) alternates with team members (2, 3)
    $slot = (int)($g['next_team_slot'] ?? 2);
    if ($me === 1) {
        $other = $slot === 2 ? 3 : 2;
        if (player_has_cards($g, $slot)) return [$slot, $slot === 2 ? 3 : 2];
        if (player_has_cards($g, $other)) return [$other, $other === 2 ? 3 : 2];
        if (player_has_cards($g, 1)) return [1, $slot];
        return [$slot, $slot === 2 ? 3 : 2];
    } else {
        if (player_has_cards($g, 1)) return [1, $slot];
        $other = $me === 2 ? 3 : 2;
        if (player_has_cards($g, $other)) return [$other, $other === 2 ? 3 : 2];
        return [$me, $slot];
    }
}

// ---------- Load / save game ----------
function load_game($room) {
    $db = get_db();
    $stmt = $db->prepare('SELECT * FROM games WHERE room_code = ?');
    $stmt->execute([$room]);
    $g = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$g) fail('Room not found');
    return $g;
}
// Locks the game row for the duration of the current transaction, so two
// overlapping requests (e.g. a double-tap on a slow connection) can't both
// read the same stale state and both mutate it — the second one blocks
// until the first commits, then reads the already-updated row.
function load_game_locked($room) {
    $db = get_db();
    $stmt = $db->prepare('SELECT * FROM games WHERE room_code = ? FOR UPDATE');
    $stmt->execute([$room]);
    $g = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$g) { $db->rollBack(); fail('Room not found'); }
    return $g;
}
function save_game($room, $fields) {
    $db = get_db();
    $sets = []; $vals = [];
    foreach ($fields as $k => $v) { $sets[] = "$k = ?"; $vals[] = $v; }
    $vals[] = $room;
    $db->prepare('UPDATE games SET ' . implode(', ', $sets) . ' WHERE room_code = ?')->execute($vals);
}
function identify_player($g, $token) {
    if ($token === $g['player1_token']) return 1;
    if ($token === $g['player2_token']) return 2;
    for ($p = 3; $p <= 6; $p++) {
        if (!empty($g['player' . $p . '_token']) && $token === $g['player' . $p . '_token']) return $p;
    }
    fail('Invalid token for this room');
}

// ---------- Deal a fresh round ----------
// 3-player deal rotation, exactly as printed in the rulebook:
// "Team member 1, individual, team member 2, individual, ..." — a 4-phase
// repeating cycle. deal_cycle_index (0-3) tracks position in that cycle;
// it advances by 1 every round, independent of anything that happens
// mid-round. Player-slot values: 2 = team member 1, 1 = individual, 3 = team member 2.
const DEAL_ROTATION_3P = [2, 1, 3, 1];
// 4-player: even round-robin around the table, seats 1-2-3-4 alternating
// Diamond/Circle (partners sit across from each other).
const DEAL_ROTATION_4P = [1, 2, 3, 4];
// 6-player: same idea, 6 seats alternating Diamond/Circle around the table.
const DEAL_ROTATION_6P = [1, 2, 3, 4, 5, 6];

function deal_round($numPlayers, $prevDealer = null, $prevCycleIndex = null) {
    $deck = make_deck();
    $hand1 = array_slice($deck, 0, 14);
    $hand2 = null; $hand3 = null; $hand4 = null; $hand5 = null; $hand6 = null;
    if ($numPlayers === 3) {
        $hand2 = array_slice($deck, 14, 7);
        $hand3 = array_slice($deck, 21, 7);
        $rest = array_slice($deck, 28);
    } elseif ($numPlayers === 4) {
        $hand1 = array_slice($deck, 0, 7);
        $hand2 = array_slice($deck, 7, 7);
        $hand3 = array_slice($deck, 14, 7);
        $hand4 = array_slice($deck, 21, 7);
        $rest = array_slice($deck, 28);
    } elseif ($numPlayers === 6) {
        // No crib in 6-player mode — every dealt card gets placed, none reserved.
        $hand1 = array_slice($deck, 0, 4);
        $hand2 = array_slice($deck, 4, 4);
        $hand3 = array_slice($deck, 8, 4);
        $hand4 = array_slice($deck, 12, 4);
        $hand5 = array_slice($deck, 16, 4);
        $hand6 = array_slice($deck, 20, 4);
        $rest = array_slice($deck, 24);
    } else {
        $hand2 = array_slice($deck, 14, 14);
        $rest = array_slice($deck, 28);
    }
    $cut = array_shift($rest);
    $heels = (substr($cut, 0, -1) === 'J') ? 1 : 0;
    $grid = array_fill(0, 5, array_fill(0, 5, null));
    $grid[2][2] = $cut; // center cell holds the cut/starter card immediately

    if ($numPlayers === 3) {
        $cycleIndex = $prevCycleIndex === null ? 0 : ($prevCycleIndex + 1) % 4;
        $dealer = DEAL_ROTATION_3P[$cycleIndex];
        $starter = DEAL_ROTATION_3P[($cycleIndex + 1) % 4];
        if ($starter === 1) {
            // Individual starts — the following team-member handoff is whichever
            // team slot comes two steps ahead in the rotation.
            $nextTeamSlot = DEAL_ROTATION_3P[($cycleIndex + 2) % 4];
        } else {
            // A team member starts directly — after the individual's next turn,
            // the OTHER team member is due.
            $nextTeamSlot = $starter === 2 ? 3 : 2;
        }
    } elseif ($numPlayers === 4) {
        $cycleIndex = $prevCycleIndex === null ? 0 : ($prevCycleIndex + 1) % 4;
        $dealer = DEAL_ROTATION_4P[$cycleIndex];
        $starter = DEAL_ROTATION_4P[($cycleIndex + 1) % 4];
        $nextTeamSlot = 2; // unused in 4p mode
    } elseif ($numPlayers === 6) {
        $cycleIndex = $prevCycleIndex === null ? 0 : ($prevCycleIndex + 1) % 6;
        $dealer = DEAL_ROTATION_6P[$cycleIndex];
        $starter = DEAL_ROTATION_6P[($cycleIndex + 1) % 6];
        $nextTeamSlot = 2; // unused in 6p mode
    } else {
        $dealer = $prevDealer === 1 ? 2 : 1;
        $starter = $dealer === 1 ? 2 : 1;
        $nextTeamSlot = 2;
        $cycleIndex = 0;
    }

    $fields = [
        'dealer' => $dealer,
        'turn' => $starter,
        'next_team_slot' => $nextTeamSlot,
        'deal_cycle_index' => $cycleIndex,
        'hand1' => json_encode($hand1), 'hand2' => json_encode($hand2),
        'hand1_pos' => 0, 'hand2_pos' => 0,
        'pending1' => null, 'pending2' => null,
        'discards1' => 0, 'discards2' => 0,
        'crib' => json_encode([]),
        'cut_card' => $cut,
        'grid' => json_encode($grid),
        'heels_awarded' => $heels,
        'last_round_summary' => null,
        'status' => 'playing',
    ];
    if ($numPlayers === 3 || $numPlayers === 4 || $numPlayers === 6) {
        $fields['hand3'] = json_encode($hand3);
        $fields['hand3_pos'] = 0;
        $fields['pending3'] = null;
        $fields['discards3'] = 0;
    }
    if ($numPlayers === 4 || $numPlayers === 6) {
        $fields['hand4'] = json_encode($hand4);
        $fields['hand4_pos'] = 0;
        $fields['pending4'] = null;
        $fields['discards4'] = 0;
    }
    if ($numPlayers === 6) {
        $fields['hand5'] = json_encode($hand5);
        $fields['hand5_pos'] = 0;
        $fields['pending5'] = null;
        $fields['discards5'] = 0;
        $fields['hand6'] = json_encode($hand6);
        $fields['hand6_pos'] = 0;
        $fields['pending6'] = null;
        $fields['discards6'] = 0;
    }
    return $fields;
}

// ---------- Build the state view sent to a specific player ----------
function build_state($g, $me) {
    $grid = json_decode($g['grid'], true);
    $crib = json_decode($g['crib'] ?? '[]', true) ?: [];
    $myHand = json_decode($g['hand' . $me] ?? '[]', true) ?: [];
    $myPos = $g['hand' . $me . '_pos'];
    $myPending = $g['pending' . $me];
    $myDiscards = (int)$g['discards' . $me];
    $numPlayers = (int)($g['num_players'] ?? 2);
    $myTarget = discard_target($numPlayers, $me);
    // hand_pos already advanced past the pending card at flip time, so the
    // face-down pile remaining is simply count - pos — no extra subtraction needed.
    $cardsLeftInHand = count($myHand) - $myPos;
    $discardsOwed = $myTarget - $myDiscards;
    // Forced-to-crib: once remaining cards (including any pending) can't all fit on the board
    // without first using up the discards you still owe, the current pending card must go to crib.
    $forcedCrib = $myPending && $discardsOwed > 0 && ($cardsLeftInHand < $discardsOwed);

    $others = [];
    for ($p = 1; $p <= $numPlayers; $p++) {
        if ($p === $me) continue;
        $pHand = json_decode($g['hand' . $p] ?? '[]', true) ?: [];
        $others[] = [
            'id' => $p,
            'name' => $g['player' . $p . '_name'] ?: ('Player ' . $p),
            'side' => player_side($numPlayers, $p),
            'isTeammate' => player_side($numPlayers, $p) === player_side($numPlayers, $me),
            'role' => ($numPlayers === 3) ? ($p === 1 ? 'individual' : 'team') : player_side($numPlayers, $p),
            'cardsRemaining' => max(0, count($pHand) - $g['hand' . $p . '_pos']),
            'discardsUsed' => (int)$g['discards' . $p],
            'discardTarget' => discard_target($numPlayers, $p),
        ];
    }

    return [
        'room' => $g['room_code'],
        'status' => $g['status'],
        'me' => $me,
        'numPlayers' => $numPlayers,
        'myRole' => player_side($numPlayers, $me),
        'isIndividual' => $me === 1 && $numPlayers === 3,
        'dealer' => (int)$g['dealer'],
        'dealerSide' => player_side($numPlayers, (int)$g['dealer']),
        'turn' => (int)$g['turn'],
        'isMyTurn' => (int)$g['turn'] === $me,
        'grid' => $grid,
        'cutCard' => $g['cut_card'],
        'heelsAwarded' => (bool)$g['heels_awarded'],
        'myCardsRemaining' => max(0, $cardsLeftInHand),
        'myName' => $g['player' . $me . '_name'] ?: ('Player ' . $me),
        'turnName' => $g['player' . (int)$g['turn'] . '_name'] ?: ('Player ' . (int)$g['turn']),
        // Peek at the next face-down card in your own hand (never anyone else's)
        'myNextCard' => ($cardsLeftInHand > 0 && isset($myHand[$myPos])) ? $myHand[$myPos] : null,
        'myDiscardTarget' => $myTarget,
        'otherPlayers' => $others,
        'myPending' => $myPending,
        'myDiscardsUsed' => $myDiscards,
        'forcedCrib' => $forcedCrib,
        'cribCount' => count($crib),
        'score1Total' => (int)$g['score1_total'],
        'score2Total' => (int)$g['score2_total'],
        'lastRoundSummary' => $g['last_round_summary'] ? json_decode($g['last_round_summary'], true) : null,
        'winner' => $g['winner'] !== null ? (int)$g['winner'] : null,
        'bothJoined' => (function() use ($g, $numPlayers) {
            for ($p = 1; $p <= $numPlayers; $p++) if (!$g['player' . $p . '_token']) return false;
            return true;
        })(),
        'playersJoined' => (function() use ($g, $numPlayers) {
            $n = 0;
            for ($p = 1; $p <= $numPlayers; $p++) if ($g['player' . $p . '_token']) $n++;
            return $n;
        })(),
    ];
}

// ---------- Score the full board at round end ----------
// The board can fill to 24 squares before a player has personally been
// forced to flip their remaining cards (e.g. if both players simply place
// their first 12 without ever choosing to discard early). Once the board
// is full, neither player has anywhere left to place a card — so any cards
// still sitting unflipped in either hand (or currently pending) MUST go to
// the crib. This runs right before scoring to guarantee the crib always
// ends up with exactly 4 discards, regardless of how play was sequenced.
function auto_complete_crib($g, $fields) {
    $numPlayers = (int)($g['num_players'] ?? 2);
    $crib = json_decode($fields['crib'] ?? $g['crib'], true);
    for ($p = 1; $p <= $numPlayers; $p++) {
        $hand = json_decode($g['hand' . $p], true);
        $pos = $fields['hand' . $p . '_pos'] ?? $g['hand' . $p . '_pos'];
        $discards = $fields['discards' . $p] ?? $g['discards' . $p];
        $target = discard_target($numPlayers, $p);
        $pending = array_key_exists('pending' . $p, $fields) ? $fields['pending' . $p] : $g['pending' . $p];

        if ($pending) {
            $crib[] = $pending;
            $discards++;
            $pending = null;
        }
        while ($discards < $target && $pos < count($hand)) {
            $crib[] = $hand[$pos];
            $pos++;
            $discards++;
        }

        $fields['hand' . $p . '_pos'] = $pos;
        $fields['discards' . $p] = $discards;
        $fields['pending' . $p] = $pending;
    }
    $fields['crib'] = json_encode($crib);
    return $fields;
}

function score_round_and_advance($g) {
    $grid = json_decode($g['grid'], true);
    $crib = json_decode($g['crib'], true);
    $cut = $g['cut_card'];

    $colScores = []; $rowScores = []; $flushes = [];
    for ($c = 0; $c < 5; $c++) {
        $hand = [];
        for ($r = 0; $r < 5; $r++) $hand[] = $grid[$r][$c];
        if ($fi = flush_info($hand, false)) $flushes[] = $fi + ['side' => 'diamond'];
        $cutIdx = ($c === 2) ? 2 : -1; // column 3 contains the cut card at row index 2
        $colScores[] = score_hand($hand, $cut, false, $cutIdx, $c === 2);
    }
    for ($r = 0; $r < 5; $r++) {
        $hand = $grid[$r];
        if ($fi = flush_info($hand, false)) $flushes[] = $fi + ['side' => 'circle'];
        $cutIdx = ($r === 2) ? 2 : -1;
        $rowScores[] = score_hand($hand, $cut, false, $cutIdx, $r === 2);
    }

    $numPlayers = (int)($g['num_players'] ?? 2);
    if (uses_crib($numPlayers)) {
        $cribCards = array_merge($crib, [$cut]);
        $cribIncomplete = count($cribCards) !== 5;
        $cribScore = $cribIncomplete ? 0 : score_hand($cribCards, $cut, true, count($cribCards) - 1);
        if (!$cribIncomplete && ($fi = flush_info($cribCards, true))) $flushes[] = $fi + ['side' => player_side($numPlayers, (int)$g['dealer'])];
    } else {
        $cribCards = [];
        $cribIncomplete = false;
        $cribScore = 0;
    }

    $dealer = (int)$g['dealer'];
    $heels = (int)$g['heels_awarded'] === 1 ? 2 : 0;

    $diamondTotal = array_sum($colScores);
    $circleTotal = array_sum($rowScores);
    if (player_side($numPlayers, $dealer) === 'diamond') { $diamondTotal += $cribScore + $heels; }
    else { $circleTotal += $cribScore + $heels; }

    $margin1 = 0; $margin2 = 0;
    if ($diamondTotal > $circleTotal) $margin1 = $diamondTotal - $circleTotal;
    elseif ($circleTotal > $diamondTotal) $margin2 = $circleTotal - $diamondTotal;

    $newTotal1 = (int)$g['score1_total'] + $margin1;
    $newTotal2 = (int)$g['score2_total'] + $margin2;

    $summary = [
        'colScores' => $colScores, 'rowScores' => $rowScores,
        'cribScore' => $cribScore, 'heels' => $heels, 'dealer' => $dealer,
        'dealerSide' => player_side($numPlayers, $dealer),
        'cribIncomplete' => $cribIncomplete,
        'usesCrib' => uses_crib($numPlayers),
        'discards1' => (int)$g['discards1'], 'discards2' => (int)$g['discards2'],
        'diamondTotal' => $diamondTotal, 'circleTotal' => $circleTotal,
        'margin1' => $margin1, 'margin2' => $margin2,
        'cutCard' => $cut, 'crib' => $cribCards, 'grid' => $grid,
        'flushes' => $flushes,
        'roundId' => (string)microtime(true),
    ];

    $fields = [
        'status' => 'round_complete',
        'score1_total' => $newTotal1, 'score2_total' => $newTotal2,
        'last_round_summary' => json_encode($summary),
    ];
    if ($newTotal1 >= WIN_TARGET || $newTotal2 >= WIN_TARGET) {
        $fields['status'] = 'finished';
        $fields['winner'] = $newTotal1 === $newTotal2 ? 0 : ($newTotal1 > $newTotal2 ? 1 : 2);
    }
    return $fields;
}

// ================= ROUTES =================
$action = $_GET['action'] ?? '';
$in = json_input();

if ($action === 'create') {
    $numPlayers = in_array((int)($in['numPlayers'] ?? 2), [2, 3, 4, 6]) ? (int)$in['numPlayers'] : 2;
    $db = get_db();
    do {
        $room = room_code();
        $exists = $db->prepare('SELECT 1 FROM games WHERE room_code = ?');
        $exists->execute([$room]);
    } while ($exists->fetch());

    $tok = token();
    $emptyGrid = array_fill(0, 5, array_fill(0, 5, null));
    $stmt = $db->prepare('INSERT INTO games (room_code, num_players, player1_token, player1_name, grid, crib) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([$room, $numPlayers, $tok, clean_name($in['name'] ?? '', 1), json_encode($emptyGrid), json_encode([])]);
    respond(['room' => $room, 'token' => $tok, 'role' => 'diamond', 'numPlayers' => $numPlayers]);
}

if ($action === 'join') {
    $room = strtoupper(trim($in['room'] ?? ''));
    if (!$room) fail('Room code required');
    $db = get_db();
    $db->beginTransaction();
    $g = load_game_locked($room);
    $numPlayers = (int)($g['num_players'] ?? 2);

    // Find the next open seat
    $slot = null;
    for ($p = 2; $p <= $numPlayers; $p++) {
        if (!$g['player' . $p . '_token']) { $slot = $p; break; }
    }
    if ($slot === null) { $db->rollBack(); fail('Room is already full'); }

    $tok = token();
    $isLastSeat = true;
    for ($p = 2; $p <= $numPlayers; $p++) {
        if ($p === $slot) continue;
        if (!$g['player' . $p . '_token']) { $isLastSeat = false; break; }
    }

    if ($isLastSeat) {
        // Everyone's in — deal the first round now
        save_game($room, array_merge(['player' . $slot . '_token' => $tok, 'player' . $slot . '_name' => clean_name($in['name'] ?? '', $slot)], deal_round($numPlayers)));
    } else {
        // 3p/4p: still waiting on more seats before dealing
        save_game($room, ['player' . $slot . '_token' => $tok, 'player' . $slot . '_name' => clean_name($in['name'] ?? '', $slot)]);
    }
    $db->commit();
    respond(['room' => $room, 'token' => $tok, 'role' => player_side($numPlayers, $slot), 'slot' => $slot]);
}

if ($action === 'state') {
    $room = strtoupper(trim($in['room'] ?? ($_GET['room'] ?? '')));
    $tok = $in['token'] ?? ($_GET['token'] ?? '');
    $g = load_game($room);
    $me = identify_player($g, $tok);
    respond(build_state($g, $me));
}

if ($action === 'flip') {
    $room = strtoupper(trim($in['room'] ?? '')); $tok = $in['token'] ?? '';
    $db = get_db();
    $db->beginTransaction();
    $g = load_game_locked($room); $me = identify_player($g, $tok);
    if ((int)$g['turn'] !== $me) { $db->rollBack(); fail('Not your turn'); }
    if ($g['pending' . $me]) { $db->rollBack(); fail('You already have a flipped card'); }
    $hand = json_decode($g['hand' . $me], true);
    $pos = $g['hand' . $me . '_pos'];
    if ($pos >= count($hand)) { $db->rollBack(); fail('No cards left to flip'); }
    save_game($room, ['pending' . $me => $hand[$pos], 'hand' . $me . '_pos' => $pos + 1]);
    $db->commit();
    respond(build_state(load_game($room), $me));
}

if ($action === 'place') {
    $room = strtoupper(trim($in['room'] ?? '')); $tok = $in['token'] ?? '';
    $row = $in['row'] ?? null; $col = $in['col'] ?? null;
    $db = get_db();
    $db->beginTransaction();
    $g = load_game_locked($room); $me = identify_player($g, $tok);
    if ((int)$g['turn'] !== $me) { $db->rollBack(); fail('Not your turn'); }
    $pending = $g['pending' . $me];
    if (!$pending) { $db->rollBack(); fail('Flip a card first'); }
    if ($row === 2 && $col === 2) { $db->rollBack(); fail('Center square is the cut card'); }
    if ($row < 0 || $row > 4 || $col < 0 || $col > 4) { $db->rollBack(); fail('Invalid square'); }

    $state = build_state($g, $me);
    if ($state['forcedCrib']) { $db->rollBack(); fail('You must send this card to the crib'); }

    $grid = json_decode($g['grid'], true);
    if ($grid[$row][$col] !== null) { $db->rollBack(); fail('Square already filled'); }
    $grid[$row][$col] = $pending;

    $fields = ['grid' => json_encode($grid), 'pending' . $me => null];

    // Check if the board (24 non-center squares) is now full
    $filled = 0;
    for ($r = 0; $r < 5; $r++) for ($c = 0; $c < 5; $c++)
        if (!($r === 2 && $c === 2) && $grid[$r][$c] !== null) $filled++;

    if ($filled >= 24) {
        $fields = auto_complete_crib($g, $fields);
        $tmp = array_merge($g, $fields);
        $fields = array_merge($fields, score_round_and_advance($tmp));
    } else {
        $tmp = array_merge($g, $fields);
        [$fields['turn'], $fields['next_team_slot']] = next_turn($tmp, $me);
    }
    save_game($room, $fields);
    $db->commit();
    respond(build_state(load_game($room), $me));
}

if ($action === 'discard') {
    $room = strtoupper(trim($in['room'] ?? '')); $tok = $in['token'] ?? '';
    $db = get_db();
    $db->beginTransaction();
    $g = load_game_locked($room); $me = identify_player($g, $tok);
    $numPlayers = (int)($g['num_players'] ?? 2);
    $myTarget = discard_target($numPlayers, $me);
    if ((int)$g['turn'] !== $me) { $db->rollBack(); fail('Not your turn'); }
    $pending = $g['pending' . $me];
    if (!$pending) { $db->rollBack(); fail('Flip a card first'); }
    if ((int)$g['discards' . $me] >= $myTarget) { $db->rollBack(); fail('No discards remaining'); }

    $crib = json_decode($g['crib'], true);
    $crib[] = $pending;
    $fields = [
        'crib' => json_encode($crib),
        'discards' . $me => (int)$g['discards' . $me] + 1,
        'pending' . $me => null,
    ];

    // Per the rules, discarding doesn't end your turn — immediately flip the next card
    $hand = json_decode($g['hand' . $me], true);
    $pos = $g['hand' . $me . '_pos'];
    if ($pos < count($hand)) {
        $fields['pending' . $me] = $hand[$pos];
        $fields['hand' . $me . '_pos'] = $pos + 1;
    } else {
        // nothing left to flip — pass turn to whichever player can still act
        $tmp = array_merge($g, $fields);
        [$fields['turn'], $fields['next_team_slot']] = next_turn($tmp, $me);
    }
    save_game($room, $fields);
    $db->commit();
    respond(build_state(load_game($room), $me));
}

if ($action === 'next_round') {
    $room = strtoupper(trim($in['room'] ?? '')); $tok = $in['token'] ?? '';
    $db = get_db();
    $db->beginTransaction();
    $g = load_game_locked($room); $me = identify_player($g, $tok);
    if ($g['status'] !== 'round_complete') { $db->rollBack(); fail('Round is not complete'); }
    $numPlayers = (int)($g['num_players'] ?? 2);
    save_game($room, deal_round($numPlayers, (int)$g['dealer'], (int)($g['deal_cycle_index'] ?? 0)));
    $db->commit();
    respond(build_state(load_game($room), $me));
}

if ($action === 'new_game') {
    $room = strtoupper(trim($in['room'] ?? '')); $tok = $in['token'] ?? '';
    $db = get_db();
    $db->beginTransaction();
    $g = load_game_locked($room); $me = identify_player($g, $tok);
    $numPlayers = (int)($g['num_players'] ?? 2);
    save_game($room, array_merge(deal_round($numPlayers), ['score1_total' => 0, 'score2_total' => 0, 'winner' => null]));
    $db->commit();
    respond(build_state(load_game($room), $me));
}

fail('Unknown action');
