"""MLP-529. Все тесты изолированы от эфира, счётчика и токена."""
import json
import os
import struct
import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock, patch
from urllib.parse import parse_qs, urlsplit

with patch.dict(os.environ, STREAM_COMMANDER_HOME=str(Path(__file__).parent / "unused-test-home")):
    import commander as cmd
    from commander import simulate

from media import MPC, duration, variables
from program import Deck, Item, Show, clock, load, stamp


def clip(seconds=300, name="clip"):
    return Item(name, name, "break", seconds)


def episode(name="series", seconds=600, **options):
    return Item(name, name, "episode", seconds, **options)


class ObsHostTest(unittest.TestCase):
    def test_obs_host_for_requests_and_events(self):
        self.addCleanup(cmd.configure, {})
        for cfg, host in (({"obs_host": "obs.example.test"}, "obs.example.test"),
                          ({}, "127.0.0.1")):
            with (
                self.subTest(cfg=cfg),
                patch.multiple(cmd, STATE_FILE=Mock(), notify_site=Mock(), _last_scene=None),
                patch.object(cmd, "obs_config", return_value=(4455, "")),
                patch.object(cmd.obs, "ReqClient") as requests,
                patch.object(cmd.obs, "EventClient") as events,
                patch.object(cmd.time, "sleep", side_effect=KeyboardInterrupt),
            ):
                cmd.configure(cfg)
                with self.assertRaises(KeyboardInterrupt):
                    cmd.obs_events_loop()
                for client in (requests, events):
                    client.assert_called_once()
                    self.assertEqual(client.call_args.kwargs["host"], host)


class ProgramTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.site = Mock()
        mpc = patch.object(cmd, "MPC")
        mpc.start().side_effect = lambda *args: Mock()
        self.addCleanup(mpc.stop)
        for key, value in dict(STATE_FILE=self.root / "state", notify_site=self.site,
                               obs_client=Mock(), director=None).items():
            p = patch.object(cmd, key, value)
            p.start()
            self.addCleanup(p.stop)

    def test_mpc(self):
        path = r"D:\[WebDL]\Серия 1 + тест.mkv"
        def page(state, pos):
            return (f'<p id="filepath">{path}</p><p id="state">{state}</p>'
                    f'<p id="position">{pos}</p><p id="duration">10000</p>')
        self.assertFalse(variables(page(2, 9999)).ended)
        self.assertFalse(variables(page(1, 100)).ended)
        self.assertFalse(variables(page(0, 0)).ended)
        self.assertTrue(variables(page(1, 9999)).ended)
        with self.assertRaises(ValueError):
            variables("<html></html>")
        player = MPC()
        with patch.object(player, "http") as http:
            http.get.return_value.content = page(2, 0).encode()
            player.open(path)
            player.pause()
            player.play()
            player.stop()
            urls = [urlsplit(c.args[0]) for c in http.get.call_args_list]
            opened = next(u for u in urls if u.path == "/browser.html")
            self.assertEqual(parse_qs(opened.query), {"path": [path], "focus": ["no"]})
            self.assertIn("%20", opened.query)
            self.assertEqual([u.query for u in urls if u.path == "/command.html"][-3:],
                             ["wm_command=888", "wm_command=887", "wm_command=890"])

    def test_metadata(self):
        def box(name, data):
            return struct.pack(">I", len(data) + 8) + name + data
        path = self.root / "[Серия].mp4"
        path.write_bytes(box(b"ftyp", b"isom") + box(b"moov", box(
            b"mvhd", bytes(12) + struct.pack(">II", 1000, 22250))))
        self.assertEqual(duration(path), 22.25)
        path = self.root / "a.avi"
        path.write_bytes(b"RIFF" + bytes(4) + b"AVI LIST" + struct.pack("<I", 32) +
                         b"hdrlavih" + struct.pack("<I", 20) + struct.pack("<5I", 40000, 0, 0, 0, 150))
        self.assertEqual(duration(path), 6)
        path = self.root / "a.mkv"
        path.write_bytes(bytes.fromhex("1a45dfa38018538067ff1549a9668b448988") + struct.pack(">d", 13500))
        self.assertEqual(duration(path), 13.5)
        path.write_bytes(b"broken")
        with self.assertRaises(ValueError):
            duration(path)

    def test_deck(self):
        deck = Deck([[clip(90, "a1"), clip(90, "a2")], [clip(90, "b1"), clip(90, "b2")]])
        seen = []
        for _ in range(2):
            group = deck.pick(180)
            self.assertEqual(sum(i.seconds for i in group), 180)
            seen.extend(i.path for i in group)
        self.assertEqual([s[0] for s in seen], list("abab"))
        self.assertEqual(len(set(seen)), 4)
        self.assertEqual(len(deck.pick(420)), 4)
        self.assertFalse(Deck([[clip(421)]]).pick(300))

    def test_breaks(self):
        for goal in (180, 240, 360, 420):
            items = [episode(), episode("B", no_break=True), episode("anchor", at=1200 + goal)]
            rows = list(simulate(Show(items, Deck([[clip(60)]])), 0))
            self.assertEqual(rows[-1][0], 1200 + goal)
            self.assertEqual(next(t for t, i in rows if i.title == "B"), 600 + goal)

    def test_move(self):
        items = [episode(no_break=True), episode("extra", 300, optional=True, no_break=True),
                 episode("anchor", 10, at=720, no_break=True), episode("after")]
        rows = list(simulate(Show(items, Deck([[clip(60)]])), 0))
        self.assertEqual([i.title for t, i in rows if i.kind == "episode"],
                         ["series", "anchor", "extra", "after"])
        self.assertIn((720, items[2]), rows)

    def test_no_cut(self):
        items = [episode(seconds=601), episode("anchor", at=600)]
        rows = list(simulate(Show(items, Deck([[clip(100)]])), 0))
        self.assertEqual(rows[0][1].path, "clip")
        self.assertEqual(next(t for t, i in rows if i.title == "anchor"), 600)

    def test_table(self):
        file = Path(__file__).with_name("newyear.example.json")
        start, show = load(file, {}, fake=True)
        rows = list(simulate(show, start))
        self.assertEqual(clock("2026-12-31T18:45:00"), start)
        self.assertEqual(start, 1798731900)
        times = [t for t, i in rows if i.kind in ("episode", "clip")]
        self.assertEqual(len(times), 23)
        self.assertEqual(stamp(times[16] + 20 + 9), "00:00:00")
        times.append(rows[-1][0] + rows[-1][1].seconds)
        expected = "18:45 18:46 19:00 19:27 19:54 20:21 21:10 21:37 22:27 23:17 23:38 23:47 23:55 00:03 00:52 02:34 03:01 03:50 04:48"
        for index, hm in zip([0,1,2,3,5,6,7,8,9,10,11,14,15,18,19,20,21,22,23], expected.split()):
            day = "2026-12-31" if index < 18 else "2027-01-01"
            self.assertLessEqual(abs(times[index] - clock(day + "T" + hm)), 60, hm)

    def test_legacy(self):
        with patch.object(cmd, "episode_list", return_value=["a", "b"]):
            cmd.save_state({"episode_idx": 1, "pending": True})
            cmd.movie_shift(1)
            cmd.obs_client().set_input_settings.assert_called_with(cmd.MOVIE_SOURCE, {"local_file":"b"}, True)
            self.assertFalse(cmd.load_state()["pending"])

    def test_reserve_for_last_category(self):
        deck = Deck([[clip(300), clip(360, "other")], [clip(360, "last")]])
        self.assertEqual(deck.forecast(2, 674), 300)
        self.assertEqual(deck.turn, 0)

    def test_transfer_when_only_long_clips(self):
        items = [episode(), episode("extra", 300, optional=True, no_break=True),
                 episode("anchor", at=1100)]
        rows = list(simulate(Show(items, Deck([[clip(360)]])), 0))
        self.assertIn((1100, items[2]), rows)
        self.assertEqual(rows[-1][1].title, "extra")

    def test_output(self):
        out = cmd.Output({})
        out.mpc = Mock()
        out.start(episode())
        out.mpc.open.assert_called_once_with("series")
        out.pause(episode())
        out.mpc.pause.assert_called_once()
        out.start(episode(), resume=True)
        out.mpc.play.assert_called_once()
        out.start(clip())
        obs = cmd.obs_client()
        self.assertFalse(obs.set_input_settings.call_args.args[1]["looping"])
        obs.set_current_program_scene.assert_called_with(cmd.SCENE_BREAK)
        status = obs.get_media_input_status.return_value
        status.media_state = "OBS_MEDIA_STATE_PLAYING"
        self.assertFalse(out.ended(clip()))
        status.media_state = "OBS_MEDIA_STATE_ENDED"
        out.loaded -= 5
        self.assertTrue(out.ended(clip()))

    def test_false_end_after_file_change(self):
        """Сразу после смены файла OBS отдаёт ENDED прошлого ролика: перерыв не должен оборваться."""
        status = cmd.obs_client().get_media_input_status.return_value
        status.media_state = "OBS_MEDIA_STATE_ENDED"
        out = cmd.Output({})
        with patch.object(cmd.time, "monotonic", return_value=100) as now:
            out.start(clip())
            now.return_value = 100.05
            self.assertFalse(out.ended(clip()))
            now.return_value = 103
            self.assertTrue(out.ended(clip()))
        self.assertTrue(cmd.Output({}).ended(clip()))

    def test_chat_and_autopilot(self):
        show = Show([episode("A"), episode("B"), episode("C")], Deck([[clip(150)]]))
        out = Mock()
        d = cmd.director = cmd.Director(show, 0, out, regular=True)
        d.tick(0)
        self.assertEqual(d.current.title, "A")
        def say(text, owner=cmd.OWNER_ID):
            cmd.handle_message(dict(raw_message="Лира, " + text, user_id=owner,
                                    created_at=cmd.STARTED_AT.isoformat()))
        say("следующая серия", 1001)
        self.assertEqual(d.current.title, "A")
        say("включи перерыв")
        out.pause.assert_called_once_with(episode("A"))
        say("включи кино")
        out.start.assert_called_with(episode("A"), True)
        self.site.assert_not_called()
        d.tick(600)
        self.assertTrue(cmd.load_state()["pending"])
        self.site.assert_called_once_with("episode_ended", "A")
        say("следующая серия")
        self.assertEqual(d.current.title, "B")
        self.assertFalse(cmd.load_state()["pending"])
        say("следующая серия")
        self.assertEqual(d.current.title, "C")
        say("предыдущая серия")
        self.assertEqual(d.current.title, "B")
        say("включи конец")
        self.assertFalse(d.active)
        out.scene.assert_called_with(cmd.SCENE_END)

    def test_live_chain(self):
        show = Show([episode(), episode("B")], Deck([[clip(100)]]))
        out = Mock()
        d = cmd.director = cmd.Director(show, 10, out)
        d.tick(5)
        self.assertIsNone(d.current)
        d.tick(10)
        d.tick(610)
        self.assertEqual(d.current.kind, "break")
        cmd.on_media_input_playback_ended(Mock(input_name=cmd.BREAK_SOURCE))
        self.assertTrue(d.wake.is_set())
        out.ended.return_value = False
        d.tick(611)
        self.assertEqual(len(show.queue), 2)
        out.ended.return_value = True
        for t in [710, 810, 910]:
            d.tick(t)
        self.assertEqual(d.current.title, "B")
        d.tick(1510)
        out.scene.assert_called_with(cmd.SCENE_END)
        self.assertFalse(cmd.STATE_FILE.exists())
        self.site.assert_called_once()

    def test_check(self):
        directory = self.root / "[новый год]"
        directory.mkdir()
        path = directory / "серия [1].mp4"
        def mp4(seconds):
            return struct.pack(">I4sI4s12xII", 36, b"moov", 28, b"mvhd", 1, seconds)
        path.write_bytes(mp4(720))
        category = self.root / "breaks" / "festive"
        category.mkdir(parents=True)
        (category / "one.mp4").write_bytes(mp4(300))
        file = self.root / "program.json"
        item = {"title": "Серия", "kind": "episode", "path": str(path)}
        file.write_text(json.dumps({"start":"2026-12-31T23:45:00", "items":[item, item]}))
        cfg = {"breaks_dir":str(category.parent)}
        start, show = load(file, cfg)
        self.assertEqual(show.items[0].path, str(path))
        self.assertEqual(show.items[0].seconds, 720)
        self.assertEqual(stamp(list(simulate(show, start))[-1][0]), "00:02:00")
        path.unlink()
        with self.assertRaisesRegex(ValueError, "Серия"):
            load(file, cfg)

    def test_strike_and_overrun(self):
        file = Path(__file__).with_name("newyear.example.json")
        start, show = load(file, {"stream_delay_seconds": 10.5}, fake=True)
        rows = list(simulate(show, start + 100))
        self.assertEqual(next(t for t, i in rows if i.strike) + 30.5, clock("2027-01-01T00:00"))
        self.assertEqual(next(stamp(t) for t, i in rows if i.optional), "00:02:58")
        with self.assertRaisesRegex(ValueError, "не помещается"):
            load(file, {"stream_delay_seconds": 25}, fake=True)
        self.site.assert_not_called()

    def test_late_group(self):
        items = [episode("long", seconds=601, no_break=True), episode("short", 30, no_break=True),
                 episode("anchor", at=600)]
        rows = list(simulate(Show(items, Deck([[clip(100)]])), 0))
        self.assertEqual([i.title for _, i in rows if i.kind == "episode"], ["anchor", "long", "short"])

    def test_manual_break_does_not_miss_anchor(self):
        d = cmd.Director(Show([episode("A", 500, no_break=True), episode("anchor", at=600)],
                              Deck([[clip(300)]])), 0, Mock())
        d.tick(0)
        d._command("перерыв", 400)
        self.assertEqual(d.current.kind, "episode")
        self.assertEqual(d.current.title, "A")

    def test_pause_words(self):
        def label(text):
            body = text[cmd.TRIGGER.match(text).end():].lower()
            if not cmd.looks_like_command(body):
                return None
            return next((name for pattern, _, name in cmd.COMMANDS
                         if cmd.re.search(pattern, body)), None)
        for text, expected in {
            "Клод, пауза": "пауза", "Клод пауза!": "пауза", "Лира, поставь на паузу": "пауза",
            "Клод, пауза, пожалуйста": "пауза", "Клод, сделай паузу": "пауза",
            "Клод, поставь кино на паузу": "пауза", "Клод, стоп": "пауза",
            "Клод — стоп": "пауза", "Клод, давай стоп": "пауза", "Клод, кино стоп": "пауза",
            "Клод, останови кино": "пауза", "Клод, приостанови серию": "пауза",
            "Клод, останови, пожалуйста, кино": "пауза", "Клод, продолжай": "кино",
            "Клод, ну продолжай": "кино", "Клод, продолжи серию": "кино",
            "Клод, сними с паузы": "кино", "Клод, отмени паузу": "кино",
            "Клод, включи кино после паузы": "кино", "Клод, кино": "кино",
            "Клод, перерыв": "перерыв", "Клод, останови перерыв": "перерыв",
            "Клод, извини за паузу": None, "Клод, какая долгая пауза": None,
            "Клод, давай без пауз": None, "Клод, не надо паузы": None,
            "Клод, останови это кино": "пауза", "Клод, запусти кино после паузы": "кино",
            "Клод, останови музыку, включи кино": "кино",
            "Клод, продолжим после паузы": None, "Клод, вернёмся после паузы": None,
            "Клод, давай обсудим это после паузы": None,
            "Клод, стоп, ты это серьёзно?": None, "Клод, продолжим завтра": None,
            "Клод, продолжай рисовать": None, "Клод, а долгая будет пауза?": None,
        }.items():
            with self.subTest(text=text):
                self.assertEqual(label(text), expected)

    def test_pause_and_resume(self):
        show = Show([episode("A"), episode("B")], Deck([[clip(300)]]))
        out = Mock()
        d = cmd.Director(show, 0, out)
        d._command("пауза", 0)
        out.pause.assert_not_called()
        d.tick(0)
        out.scene.reset_mock()
        d._command("пауза", 100)
        out.pause.assert_called_once_with(episode("A"))
        out.scene.assert_not_called()
        self.assertFalse(d.active)
        self.assertEqual(d.remaining, 500)
        d._command("пауза", 110)
        out.pause.assert_called_once()
        d.tick(5000)
        self.assertEqual(d.current.title, "A")
        d._command("кино", 5000)
        out.start.assert_called_with(episode("A"), True)
        self.assertTrue(d.active)

    def test_pause_does_not_stop_waiting(self):
        show = Show([episode("A"), Item("речь", "речь", "clip", 60, at=700)], Deck([[clip(300)]]))
        d = cmd.Director(show, 0, Mock())
        d.tick(0)
        d.tick(600)
        self.assertEqual(d.current.kind, "wait")
        d._command("пауза", 650)
        self.assertTrue(d.active)
        d.tick(700)
        self.assertEqual(d.current.title, "речь")

    def test_pause_does_not_stop_strike(self):
        d = self.boot(self.midnight())
        d.tick(100)
        self.obs_status("speech", "ENDED")
        d.tick(200)
        self.assertTrue(d.current.strike)
        cmd.obs_client().trigger_media_input_action.reset_mock()
        d._command("пауза", 201)
        self.assertTrue(d.active)
        cmd.obs_client().trigger_media_input_action.assert_not_called()

    def test_resume_keeps_anchor(self):
        for resumed, kind in ((350, "episode"), (450, "wait")):
            with self.subTest(resumed=resumed):
                speech = Item("речь", "речь", "clip", 60, at=1000)
                show = Show([episode("A", no_break=True), speech], Deck([[clip(2000)]]))
                d = cmd.Director(show, 0, Mock())
                d.tick(0)
                d._command("пауза", 0)
                d._command("кино", resumed)
                self.assertEqual(d.current.kind, kind)
                d.tick(1000)
                self.assertEqual(d.current.title, "речь")

    def test_command_after_obs_restart(self):
        obs = cmd.obs_client()
        out = cmd.Output({})
        d = cmd.Director(Show([episode()], Deck([[clip()]])), 0, out)
        first = out.obs
        cmd.obs_client.reset_mock()
        d.command("начало")
        cmd.obs_client.assert_not_called()
        obs.get_current_program_scene.side_effect = ConnectionError()
        d.command("начало")
        cmd.obs_client.assert_called_once()
        obs.get_current_program_scene.side_effect = None
        self.assertIs(first, obs)

    def test_pause_without_program(self):
        with patch.object(cmd, "MOVIE_SOURCE", "Кино"):
            cmd.movie_pause()
        cmd.obs_client().trigger_media_input_action.assert_called_once_with(
            "Кино", "OBS_WEBSOCKET_MEDIA_INPUT_ACTION_PAUSE")

    def test_resume_clip(self):
        obs = cmd.obs_client()
        obs.get_input_settings.return_value.input_settings = {"local_file": "речь"}
        status = obs.get_media_input_status.return_value
        status.media_state, status.media_cursor = "OBS_MEDIA_STATE_PLAYING", 20000
        speech = Item("речь", "речь", "clip", 60)
        out = cmd.Output({})
        out.pause(speech)
        status.media_state = "OBS_MEDIA_STATE_PAUSED"
        obs.trigger_media_input_action.reset_mock()
        out.start(speech, resume=True)
        obs.set_input_settings.assert_not_called()
        obs.set_media_input_cursor.assert_not_called()
        obs.trigger_media_input_action.assert_called_once_with(
            cmd.BREAK_SOURCE, "OBS_WEBSOCKET_MEDIA_INPUT_ACTION_PLAY")

        # Ручной перерыв открыл другой файл: ролик загружается заново и перематывается.
        obs.get_input_settings.return_value.input_settings = {"local_file": "перерыв"}
        obs.get_media_input_status.side_effect = [
            Mock(media_cursor=cursor) for cursor in (1200, 1250, None, 40)]
        with patch.object(cmd.time, "sleep"):
            out.start(speech, resume=True)
        self.assertEqual(obs.get_media_input_status.side_effect.__length_hint__(), 0)
        obs.set_media_input_cursor.assert_called_once_with(cmd.BREAK_SOURCE, 20000)

    def test_break_overlay(self):
        obs = cmd.obs_client()
        obs.get_scene_item_id.return_value.scene_item_id = 7
        out = cmd.Output({})
        out.start(clip())
        obs.set_scene_item_enabled.assert_not_called()
        with patch.object(cmd, "BREAK_OVERLAY", "loading"):
            out.start(clip())
            obs.get_scene_item_id.assert_called_with(cmd.SCENE_BREAK, "loading")
            obs.set_scene_item_enabled.assert_called_with(cmd.SCENE_BREAK, 7, True)
            speech = Item("речь", "речь", "clip", 60)
            out.start(speech)
            obs.set_scene_item_enabled.assert_called_with(cmd.SCENE_BREAK, 7, False)
            obs.set_scene_item_enabled.reset_mock()
            out.start(episode())
            obs.set_scene_item_enabled.assert_not_called()
            obs.get_scene_item_id.side_effect = RuntimeError("нет источника")
            obs.trigger_media_input_action.reset_mock()
            out.start(speech)
            obs.trigger_media_input_action.assert_called_once()

    def test_change_scene(self):
        show = Show([episode("A"), episode("B")], Deck([[clip(300)]]))
        out = Mock()
        d = cmd.Director(show, 0, out)
        d.tick(0)
        out.visible.return_value = False
        d.tick(10)
        self.assertFalse(d.active)
        out.pause.assert_called_once_with(episode("A"))
        d._command("кино", 15)
        out.start.assert_called_with(episode("A"), True)

    def test_interrupted_break(self):
        deck = Deck([[clip(150, "a")], [clip(150, "b")]])
        show = Show([episode("A"), episode("B"), episode("C")], deck)
        d = cmd.Director(show, 0, Mock())
        d.tick(0)
        d.tick(600)
        self.assertEqual(d.current.path, "a")
        d._command("кино", 625)
        d.tick(1225)
        self.assertEqual(d.current.path, "b")

    def boot(self, items, now=0):
        show = Show(items, Deck([[clip(100, "a"), clip(100, "b")], [clip(100, "c")]]))
        out = cmd.Output({})
        d = cmd.Director(show, 0, out, state_file=self.root / "program-state.json")
        d.boot(now)
        return d

    def mpc_status(self, path="A", state=2, pos=120000):
        from media import Status
        return Status(path, state, pos, 600000)

    def obs_status(self, path, state="PLAYING"):
        obs = cmd.obs_client()
        obs.get_current_program_scene.return_value.current_program_scene_name = cmd.SCENE_BREAK
        obs.get_input_settings.return_value.input_settings = {"local_file": path}
        status = obs.get_media_input_status.return_value
        status.media_state = "OBS_MEDIA_STATE_" + state
        status.media_cursor = 10000
        obs.reset_mock()

    def test_restart_episode(self):
        items = [episode("A"), episode("B")]
        d = self.boot(items)
        d.tick(0)
        obs = cmd.obs_client()
        obs.get_current_program_scene.return_value.current_program_scene_name = cmd.SCENE_MOVIE
        obs.reset_mock()
        for state in (1, 2):
            with patch.object(cmd, "MPC") as player:
                player.return_value.status.return_value = self.mpc_status(state=state)
                d = self.boot(items, 120)
                d.tick(121)
                self.assertEqual(d.current.title, "A")
                self.assertEqual(d.remaining, 480)
                self.assertTrue(d.active)
                obs.set_current_program_scene.assert_not_called()
                player.return_value.open.assert_not_called()
                player.return_value.play.assert_not_called()
                if state == 1:
                    d._command("кино", 122)
                    player.return_value.play.assert_called_once()
        self.site.assert_not_called()

    def test_restart_ambiguous(self):
        items = [episode("A"), episode("B")]
        self.boot(items).tick(0)
        cmd.obs_client().reset_mock()
        with patch.object(cmd, "MPC") as player:
            player.return_value.status.return_value = self.mpc_status("OTHER")
            d = self.boot(items, 100)
            d.tick(300)
            self.assertFalse(d.active)
            cmd.obs_client().set_current_program_scene.assert_not_called()
            player.return_value.open.assert_not_called()
            d._command("кино", 350)
            player.return_value.open.assert_called_once_with("B")
            self.assertEqual(d.current.title, "B")
        self.assertFalse(cmd.STATE_FILE.exists())

    def test_restart_break(self):
        items = [episode("A"), episode("B")]
        d = self.boot(items)
        d.tick(0)
        d.output.mpc.status.return_value = self.mpc_status(state=1, pos=600000)
        cmd.obs_client().get_current_program_scene.return_value.current_program_scene_name = cmd.SCENE_MOVIE
        d.tick(600)
        self.site.assert_called_once_with("episode_ended", "A")
        self.obs_status("a")
        d = self.boot(items, 630)
        self.assertTrue(d.active)
        self.assertEqual(d.current.path, "a")
        snapshot = json.loads((self.root / "program-state.json").read_text())
        self.assertEqual(snapshot["phase"], "break")
        self.assertEqual(snapshot["break_seconds"], 300)
        self.assertEqual(snapshot["played"], ["a"])
        self.assertEqual([x.path for x in d.show.queue], ["c", "b"])
        self.assertEqual(d.show.deck.remaining[0], (clip(100, "b"),))
        cmd.obs_client().set_input_settings.assert_not_called()
        self.obs_status("a", "ENDED")
        d.tick(700)
        self.assertEqual(d.current.path, "c")
        self.obs_status("c", "ENDED")
        d = self.boot(items, 800)
        d.tick(800)
        self.assertEqual(d.current.path, "b")
        self.obs_status("b", "ENDED")
        d.output.loaded -= 100
        d.tick(900)
        d.output.mpc.open.assert_called_once_with("B")
        self.site.assert_called_once()

    def test_restart_manual(self):
        items = [episode("A"), episode("B")]
        d = self.boot(items)
        d.tick(0)
        d._command("перерыв", 20)
        self.obs_status("a")
        d = self.boot(items, 21)
        self.assertEqual(d.held.title, "A")
        self.assertEqual(len(d.manual), 2)
        d.output.mpc.status.return_value = self.mpc_status(state=1)
        d._command("кино", 22)
        d.output.mpc.play.assert_called_once()
        d.output.mpc.open.assert_not_called()

    def midnight(self):
        return [Item("speech", "speech", "clip", 80, no_break=True, at=100),
                Item("strike", "strike", "clip", 40, no_break=True, at=200, strike=True),
                Item("anthem", "anthem", "clip", 60, no_break=True), episode("B")]

    def test_restart_midnight(self):
        items = self.midnight()
        d = self.boot(items)
        d.tick(100)
        self.assertEqual(json.loads((self.root / "program-state.json").read_text())["phase"], "midnight")
        self.obs_status("speech")
        d = self.boot(items, 150)
        d.tick(150)
        cmd.obs_client().set_input_settings.assert_not_called()
        self.obs_status("speech", "ENDED")
        d.tick(180)
        d = self.boot(items, 190)
        d.tick(199)
        self.assertEqual(d.current.kind, "wait")
        d.tick(200)
        self.assertEqual(d.current.path, "strike")
        self.obs_status("strike")
        d = self.boot(items, 212)
        d.tick(212)
        cmd.obs_client().set_input_settings.assert_not_called()
        self.obs_status("strike", "ENDED")
        d.tick(240)
        self.assertEqual(d.current.path, "anthem")
        self.obs_status("anthem", "ENDED")
        d = self.boot(items, 300)
        d.tick(300)
        d.output.mpc.open.assert_called_once_with("B")

    def test_restart_after_midnight(self):
        items = self.midnight()
        d = self.boot(items)
        d.tick(100)
        self.obs_status("wrong")
        d = self.boot(items, 350)
        self.assertFalse(d.active)
        d._command("кино", 360)
        self.assertEqual(d.current.path, "B")
        cmd.obs_client().set_input_settings.assert_not_called()

    def test_restart_deferred(self):
        items = [episode("A", 90, no_break=True), episode("extra", 30, optional=True, no_break=True),
                 *self.midnight()]
        d = self.boot(items)
        d.tick(0)
        self.obs_status("wrong")
        d = self.boot(items, 99)
        self.assertEqual(d.show.items[-2].path, "extra")
        d._command("кино", 100)
        self.assertEqual(d.current.path, "speech")

    def test_restart_end_and_reset(self):
        items = [episode("A")]
        d = self.boot(items)
        d.tick(0)
        d.output.mpc.status.return_value = self.mpc_status(state=1, pos=600000)
        cmd.obs_client().get_current_program_scene.return_value.current_program_scene_name = cmd.SCENE_MOVIE
        d.tick(600)
        cmd.obs_client().reset_mock()
        d = self.boot(items, 700)
        d.tick(700)
        self.assertFalse(d.active)
        cmd.obs_client().set_current_program_scene.assert_not_called()
        cmd.save_state({"episode_idx": 9})
        with patch.object(cmd, "BASE_DIR", self.root), patch("sys.argv", ["commander.py", "--reset-program"]):
            cmd.main()
        self.assertFalse((self.root / "program-state.json").exists())
        self.assertEqual(cmd.load_state()["episode_idx"], 9)

    def test_atomic_and_mismatch(self):
        items = [episode("A"), episode("B")]
        d = self.boot(items)
        d.tick(0)
        file = self.root / "program-state.json"
        previous = file.read_bytes()
        with patch("os.replace", side_effect=OSError("disk full")), self.assertRaises(OSError):
            d._command("конец", 90)
        self.assertEqual(file.read_bytes(), previous)
        self.assertEqual(list(self.root.iterdir()), [file])
        d.tick(91)
        self.assertFalse(json.loads(file.read_text())["active"])
        with self.assertRaisesRegex(ValueError, "reset-program"):
            self.boot([episode("changed")])
        file.write_text("{")
        with self.assertRaisesRegex(ValueError, "reset-program"):
            self.boot(items)

    def test_registry(self):
        reg = Mock()
        reg.OpenKey.return_value.__enter__ = Mock(return_value="settings")
        reg.OpenKey.return_value.__exit__ = Mock(return_value=False)
        with patch.dict("sys.modules", winreg=reg), patch("sys.platform", "win32"):
            reg.QueryValueEx.return_value = (1, 4)
            with self.assertLogs("commander", level="WARNING") as logs:
                cmd.check_after_playback()
            self.assertIn("AfterPlayback", logs.output[0])
            reg.OpenKey.assert_called_once_with(reg.HKEY_CURRENT_USER, r"Software\MPC-HC\MPC-HC\Settings")
            reg.QueryValueEx.assert_called_once_with("settings", "AfterPlayback")
            reg.QueryValueEx.return_value = (0, 4)
            with self.assertNoLogs("commander", level="WARNING"):
                cmd.check_after_playback()

    def test_example_paths(self):
        data = json.loads(Path(__file__).with_name("newyear.example.json").read_text(encoding="utf-8"))
        rows = data["items"]
        self.assertFalse(any("track" in i or ".m3u8" in i["path"] for i in rows))
        self.assertEqual([i for i,r in enumerate(rows) if r.get("note") == "файл появится позже"],
                         [0,1,15,16,17,19,22])
        self.assertEqual(rows[10]["path"], r"D:\downloads\MLP Tell Your Tale 1\mlp.tell.your.tale.s01e37-40.mkv")

    def test_restart_stale_manual_before_anchor(self):
        items = [episode("A", 120, no_break=True),
                 Item("anchor", "anchor", "clip", 60, at=500)]
        d = self.boot(items)
        d.tick(0)
        d._command("перерыв", 10)
        self.obs_status("a", "ENDED")
        d = self.boot(items, 500)
        d.tick(500)
        self.assertEqual(d.current.path, "anchor")
        d.output.mpc.open.assert_not_called()

    def test_restart_missed_strike(self):
        items = self.midnight()
        d = self.boot(items)
        d.tick(100)
        self.obs_status("speech", "ENDED")
        d.tick(180)
        d = self.boot(items, 210)
        d.tick(210)
        self.assertEqual(d.current.kind, "wait")
        d.tick(240)
        self.assertEqual(d.current.path, "anthem")

    def test_restart_late_speech(self):
        items = self.midnight()
        self.boot(items).tick(100)
        self.obs_status("speech", "PAUSED")
        d = self.boot(items, 199)
        d.tick(200)
        self.assertEqual(d.current.path, "strike")

    def test_restart_ambiguous_break(self):
        items = [episode("A"), episode("B")]
        d = self.boot(items)
        d.tick(0)
        d.output.mpc.status.return_value = self.mpc_status(state=1, pos=600000)
        cmd.obs_client().get_current_program_scene.return_value.current_program_scene_name = cmd.SCENE_MOVIE
        d.tick(600)
        self.obs_status("different")
        d = self.boot(items, 650)
        self.assertFalse(d.active)
        d.tick(660)
        cmd.obs_client().set_current_program_scene.assert_not_called()
        d._command("кино", 670)
        d.output.mpc.open.assert_called_once_with("B")
        self.assertEqual(d.show.queue, [])
        self.site.assert_called_once()

    def test_full_evening_with_restarts(self):
        file = Path(__file__).with_name("newyear.example.json")
        start, show = load(file, {}, fake=True)
        expected = [(t, i.kind, i.title) for t, i in simulate(show, start)]
        state_file = self.root / "program-state.json"
        now = start
        actual = []
        for step in range(len(expected) + 1):
            start, show = load(file, {}, fake=True)
            out = cmd.Output({})
            if step:
                if current.kind == "episode":
                    cmd.obs_client().get_current_program_scene.return_value.current_program_scene_name = cmd.SCENE_MOVIE
                    out.mpc.status.return_value = self.mpc_status(current.path, 1, 600000)
                elif current.kind != "wait":
                    self.obs_status(current.path, "ENDED")
            d = cmd.Director(show, start, out, state_file=state_file)
            d.boot(now)
            d.tick(now)
            current = d.current
            if current is None:
                break
            actual.append((now, current.kind, current.title))
            now = current.at if current.kind == "wait" else now + current.seconds
        self.assertEqual(actual, expected)
        self.assertEqual(self.site.call_count, 11)
        self.assertEqual(json.loads(state_file.read_text())["phase"], "done")

    def test_restart_paused_strike_after_block(self):
        items = self.midnight()
        d = self.boot(items)
        d.tick(100)
        self.obs_status("speech", "ENDED")
        d.tick(200)
        self.obs_status("strike")
        d._command("конец", 210)
        self.obs_status("strike", "PAUSED")
        d = self.boot(items, 400)
        d._command("кино", 400)
        self.assertEqual(d.current.path, "B")
        cmd.obs_client().set_input_settings.assert_not_called()
