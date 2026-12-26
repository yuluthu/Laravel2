# Game streams

Agreed 2026-12-26. People who can't be at a game watch it on YouTube or Twitch beside its live score.

## Approaches

- **A link per pitch, with a game's own link replacing it (chosen):** one paste covers a camera that stays
  on a pitch, and a game can still have its own stream, or its own recording afterwards.
- **Per game only:** simple, but the same link is pasted into every game on a pitch.
- **Per pitch only:** no recordings of single games.

## What people see

- "View stream" on a game's page, for everyone, whenever the game has a stream. Hidden in focus mode.
- It opens the watching view (`/events/{event}/games/{game}/stream`): the player above the live game, with
  no scoring buttons, even for the timekeeper. The timekeeping page itself never loads a player.
- Event admins set pitch links in the event's settings, and a game's own link on its page at any time:
  before, during or after the game. Clearing it goes back to the pitch's link.
- A changed link reaches people already watching a game that is under way. Score updates don't restart the video.

## Rules

- Accepted: YouTube video, live, short and youtu.be links; Twitch channel and video links. A start time in
  the link (`t=1h2m3s`) is kept, so one recording of a whole day can serve several games.
- The player address is built from the id in the link, never from the link itself.
- A Twitch channel link isn't used once its game has finished: it would show whatever is on now.
- Twitch only shows its player on https sites, or at `http://localhost`; a worktree's `*.localhost` address stays blank.
- A pitch's link belongs to the whole event. When it is replaced on day two, day one's games follow it
  unless they have their own link.

## Left out

Autoplay, several streams per game, switching the pitch's stream off for one game, links to a YouTube
channel (they carry no video id), and a stream badge on the event page.
