"""No network or real configuration: test installer configuration transforms."""
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('installer', Path(__file__).resolve().parents[1]/'install.py')
installer = importlib.util.module_from_spec(spec)
spec.loader.exec_module(installer)


class InstallerTests(unittest.TestCase):
    def test_import_only_known_configuration(self):
        with tempfile.TemporaryDirectory() as tmp:
            p = Path(tmp)/'private'
            p.mkdir()
            (p/'connection.json').write_text(json.dumps({'UAI_ACTION_URL':'https://wiki.example.invalid/w/api.php',
                'UAI_REST_URL':'https://wiki.example.invalid/w/rest.php','UAI_CLIENT_ID':'synthetic',
                'UAI_EXPECTED_ACTOR_ID':'7','UAI_ALLOW_WRITES':'1','UAI_OAUTH_DIR':'old','UAI_FILE_DIRECTORY':'old'}))
            d = installer.configured_settings(p.parent)
            installer.validate(d)
            self.assertEqual(set(d), set(installer.REQUIRED))
    def test_origin_guard(self):
        d = dict(zip(installer.REQUIRED,['https://a.example.invalid/api.php','https://b.example.invalid/rest.php','x','1']))
        with self.assertRaises(ValueError):
            installer.validate(d)
    def test_fresh_connector(self):
        r = installer.connector_config('[features]\nfoo=true\n','userai',Path('/fixture/new'),'/bin/node',False)
        self.assertIn('[features]\nfoo=true',r)
        self.assertIn('[mcp_servers.userai]',r)
    def test_old_connector_requires_explicit_replacement(self):
        old = '[mcp_servers.userai]\ncommand="old"\n'
        with self.assertRaises(ValueError):
            installer.connector_config(old,'userai',Path('/fixture/new'),'/bin/node',False)
    def test_replace_only_selected_connector(self):
        old = '[mcp_servers.other]\ncommand="untouched"\n[mcp_servers.userai]\ncommand="old"\n[mcp_servers.userai.env]\nUAI_ALLOW_WRITES="1"\n[features]\nfoo=true\n'
        r = installer.connector_config(old,'userai',Path('/fixture/new'),'/bin/node',True)
        self.assertIn('[mcp_servers.other]\ncommand="untouched"',r)
        self.assertIn('[features]\nfoo=true',r)
        self.assertNotIn('UAI_ALLOW_WRITES',r)
        self.assertNotIn('command="old"',r)
    def test_quoted_existing_connector_refused(self):
        with self.assertRaises(ValueError):
            installer.connector_config('[mcp_servers."userai"]\ncommand="old"\n','userai',Path('/fixture/new'),'/bin/node',True)


if __name__ == '__main__':
    unittest.main()
