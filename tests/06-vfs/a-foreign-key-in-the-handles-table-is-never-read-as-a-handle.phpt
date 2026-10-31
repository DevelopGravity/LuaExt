--TEST--
A key a script plants in the handles registry table is never read as a handle by remove or rename
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// With debugMutate a script can reach the registry and so the table the
// extension keeps its open handles in. Anything it plants there as a key must
// be ignored when os.remove / os.rename walk the table to orphan handles: the
// identity gate is what stops a table, a string or a lookalike from being cast
// to a handle struct.
$backend = new MemoryFileSystem(['/a' => 'old', '/b' => 'old']);
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true, debugMutate: true),
	filesystem: $backend,
));

var_dump($sandbox->eval(<<<'LUA'
	local real = io.open('/a', 'w')
	real:write('new')
	local other = io.open('/b', 'w')

	local handles
	for _, value in pairs(debug.getregistry()) do
		if type(value) == 'table' and value[real] == true then
			handles = value
		end
	end
	if handles == nil then return 'handles table not found' end

	-- Lookalikes: a table wearing the file metatable, a plain table, scalars.
	handles[setmetatable({}, {__name = "FILE*"})] = true
	handles[{}] = true
	handles['path'] = true
	handles[12345] = true
	handles[1.5] = true

	local removed = os.remove('/a')
	local renamed = os.rename('/b', '/c')
	-- Orphaned handles discard what they held; a write made afterwards is what
	-- close() then refuses, which proves both real handles were still found.
	real:write('again')
	other:write('again')
	local closed, message = real:close()
	local otherClosed, otherMessage = other:close()
	return removed, renamed, closed, message ~= nil, otherClosed, otherMessage ~= nil
LUA));

var_dump(array_keys($backend->files));

$sandbox->close();

?>
--EXPECT--
array(6) {
  [0]=>
  bool(true)
  [1]=>
  bool(true)
  [2]=>
  NULL
  [3]=>
  bool(true)
  [4]=>
  NULL
  [5]=>
  bool(true)
}
array(1) {
  [0]=>
  string(2) "/c"
}
