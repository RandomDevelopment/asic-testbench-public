import importlib.util
import json
import shutil
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'scripts/release'))

import notices

CARGO_LOCK = Path('miner-agent/asic-rs/Cargo.lock')
CATALOG = Path('docs/licenses/dependencies.json')
TEXTS = Path('docs/licenses/dependency-text.json')
ASIC_RS = 'cargo:asic-rs@0.8.11'


class RustNoticeTest(unittest.TestCase):
    def setUp(self):
        self.root = Path(self.enterContext(tempfile.TemporaryDirectory()))
        for name in (*notices.MANUAL_NOTICES, *notices.BUILD_INPUTS, 'composer.lock', 'package-lock.json',
                     'docs/licenses/livewire-frontend.json', CARGO_LOCK, CATALOG, TEXTS):
            target = self.root / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(ROOT / name, target)

    def read(self, path):
        return json.loads((self.root / path).read_bytes())

    def write(self, path, value):
        (self.root / path).write_text(json.dumps(value), encoding='utf-8')

    def test_rust_lock_add_remove_and_version_drift_fail(self):
        self.assertTrue(b'cargo:asic-rs@0.8.11' in notices.render(self.root), 'ASIC.rs notice missing')
        path = self.root / CARGO_LOCK
        locked = path.read_text()
        start = locked.index('[[package]]\nname = "asic-rs"')
        end = locked.index('[[package]]', start + 1)
        crate = locked[start:end]
        for change, replacement in (
            ('added', crate + crate.replace('"asic-rs"', '"another-crate"', 1)),
            ('removed', ''),
            ('version', crate.replace('0.8.11', '0.8.12', 1)),
        ):
            with self.subTest(change=change):
                path.write_text(locked[:start] + replacement + locked[end:])
                with self.assertRaisesRegex(ValueError, 'catalog does not match'):
                    notices.render(self.root)

    def test_rust_archive_checksum_must_match_cargo_lock(self):
        data = self.read(CATALOG)
        data['dependencies'][ASIC_RS]['archive_sha256'] = '0' * 64
        self.write(CATALOG, data)
        with self.assertRaisesRegex(ValueError, 'Cargo notice archive checksum mismatch'):
            notices.render(self.root)

    def test_refresh_requires_review_of_embedded_notices_before_a_crate_version_change(self):
        spec = importlib.util.spec_from_file_location(
            'refresh_cargo_notices', ROOT / 'scripts/release/refresh-cargo-notices.py',
        )
        refresh = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(refresh)
        lock = self.root / CARGO_LOCK
        locked = lock.read_text().replace('name = "libm"\nversion = "0.2.16"', 'name = "libm"\nversion = "0.2.15"')
        lock.write_text(locked)
        paths = (CATALOG, TEXTS, notices.BUILD_LOCK)
        original = [(self.root / path).read_bytes() for path in paths]

        with patch.object(refresh, 'crate_notices', side_effect=AssertionError('archive download attempted')) as download:
            with self.assertRaisesRegex(ValueError, r'cargo:libm@0\.2\.15.*review.*embedded notices'):
                refresh.refresh(self.root)
        download.assert_not_called()
        self.assertEqual([(self.root / path).read_bytes() for path in paths], original)

    def test_rust_notices_include_reviewed_attribution_missing_from_license_files(self):
        rendered = notices.render(self.root).decode('utf-8')
        cases = {
            'measurements@0.11.1': ("Copyright (c) the measurements contributors", "James O'Cull"),
            'icu_properties@2.4.0': ('© 2026 Unicode®, Inc.', 'Copyright (C) 2026 and later: Unicode, Inc. and others.'),
            'md5crypt@1.0.0': ('Copyright (c) 2003 Poul-Henning Kamp', 'documentation and/or other materials provided with the distribution.'),
            'futures-channel@0.3.34': ('Copyright (c) 2010-2011 Dmitry Vyukov', 'policies, either expressed or implied, of Dmitry Vyukov.'),
            'asic-rs-firmwares-goldshell@0.8.11': ('Adapted from pyasic miners/backends/goldshell.py', 'Adapted from pyasic web/goldshell.py'),
            'libm@0.2.16': ('Copyright (C) 2004 by Sun Microsystems', 'Copyright (c) 2005 David Schultz'),
        }
        for crate, attributions in cases.items():
            with self.subTest(crate=crate):
                section = rendered.split(f'==== cargo:{crate} ', 1)[1].split('\n==== ', 1)[0]
                for attribution in attributions:
                    self.assertIn(attribution, section)
                self.assertNotIn('<copyright holders>', section)

    def test_rust_notice_text_missing_changed_or_unused_fails(self):
        data = self.read(CATALOG)
        sha = next(iter(data['dependencies'][ASIC_RS]['files'].values()))
        texts = self.read(TEXTS)
        for change, text in (
            ('missing', {key: value for key, value in texts.items() if key != sha}),
            ('changed', {**texts, sha: texts[sha] + '\nchanged'}),
            ('unused', {**texts, '0' * 64: 'unused notice'}),
        ):
            with self.subTest(change=change):
                self.write(TEXTS, text)
                with self.assertRaisesRegex(ValueError, 'missing or changed notice text|unused notice text'):
                    notices.render(self.root)

    def test_rust_license_policy_checks_spdx_choices_and_reviewed_exceptions(self):
        archive_catalog = self.read(CATALOG)
        archive_catalog['license_exceptions'].pop('cargo:md5crypt@1.0.0', None)
        self.write(CATALOG, archive_catalog)
        with self.assertRaisesRegex(ValueError, 'license-policy exception'):
            notices.render(self.root)
        shutil.copyfile(ROOT / CATALOG, self.root / CATALOG)

        data = self.read(CATALOG)
        record = data['dependencies'][ASIC_RS]
        record['lock']['license'] = 'MIT OR (Apache-2.0 AND)'
        self.write(CATALOG, data)
        with self.assertRaisesRegex(ValueError, 'invalid Cargo SPDX'):
            notices.render(self.root)
        for expression in ('(GPL-3.0-only OR MIT) AND Apache-2.0', 'MIT OR Apache-2.0 WITH LLVM-exception'):
            with self.subTest(expression=expression):
                record['lock']['license'] = expression
                self.write(CATALOG, data)
                self.assertIn(expression.encode(), notices.render(self.root))
        for expression in ('MIT AND (GPL-3.0-only OR LGPL-3.0-only)', 'Apache-2.0 WITH LLVM-exception'):
            with self.subTest(expression=expression):
                record['lock']['license'] = expression
                self.write(CATALOG, data)
                with self.assertRaisesRegex(ValueError, 'license-policy exception'):
                    notices.render(self.root)
                data['license_exceptions'][ASIC_RS] = {'lock': record['lock'], 'decision': ' '}
                self.write(CATALOG, data)
                with self.assertRaisesRegex(ValueError, 'license-policy exception'):
                    notices.render(self.root)
                data['license_exceptions'][ASIC_RS]['decision'] = 'Test-only reviewed decision.'
                self.write(CATALOG, data)
                self.assertIn(b'Test-only reviewed decision.', notices.render(self.root))
                del data['license_exceptions'][ASIC_RS]
