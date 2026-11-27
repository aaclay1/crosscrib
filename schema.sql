-- Cross Crib Online — database schema
-- Import this via Hostinger hPanel -> Databases -> phpMyAdmin -> Import

CREATE TABLE IF NOT EXISTS games (
  room_code VARCHAR(6) PRIMARY KEY,
  status ENUM('waiting','playing','round_complete','finished') NOT NULL DEFAULT 'waiting',
  dealer TINYINT NOT NULL DEFAULT 1,          -- 1 = Diamond (creator), 2 = Circle (joiner)
  turn TINYINT NOT NULL DEFAULT 2,            -- whose turn (non-dealer starts)

  hand1 TEXT,                                  -- JSON array, Diamond's 14 dealt cards in order
  hand2 TEXT,                                  -- JSON array, Circle's 14 dealt cards in order
  hand1_pos INT NOT NULL DEFAULT 0,            -- index of next card to flip for player 1
  hand2_pos INT NOT NULL DEFAULT 0,

  pending1 VARCHAR(4) DEFAULT NULL,            -- card player 1 has flipped, awaiting place/discard
  pending2 VARCHAR(4) DEFAULT NULL,

  discards1 TINYINT NOT NULL DEFAULT 0,        -- 0,1,2 — crib discards used
  discards2 TINYINT NOT NULL DEFAULT 0,

  crib TEXT,                                   -- JSON array, up to 4 discarded cards
  cut_card VARCHAR(4) DEFAULT NULL,

  grid TEXT NOT NULL,                          -- JSON 5x5 array of card strings or null

  heels_awarded TINYINT NOT NULL DEFAULT 0,    -- 1 if His Heels already scored this round

  score1_total INT NOT NULL DEFAULT 0,         -- cumulative Total Score (persists across rounds)
  score2_total INT NOT NULL DEFAULT 0,

  last_round_summary TEXT DEFAULT NULL,        -- JSON snapshot shown on the round-complete screen
  winner TINYINT DEFAULT NULL,                 -- 1, 2, or 0 for tie, once status = finished

  player1_token VARCHAR(32) DEFAULT NULL,
  player2_token VARCHAR(32) DEFAULT NULL,

  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
