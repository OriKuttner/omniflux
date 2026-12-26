# Node.js Bridge (`stdlib/node.of`)

`stdlib/node.of` provides a generic, procedural interface for using any built-in Node.js module or npm package (such as `ioredis`, `events`, `path`, `crypto`, etc.) in pure OmniFlux without mixing JavaScript syntax.

## Importing

```omniflux
include "stdlib/node.of"
```

## Functions

- **`node_use(module_name)`**
  Loads a Node.js module or npm package via `require(module_name)`.

- **`node_new(target, args = [])`**
  Creates a new instance of a class/constructor (replaces `new Target(...args)`).

- **`node_call(target, method_name, args = [])`**
  Calls a method on a module or instance procedurally and automatically awaits Promises.

- **`node_on(target, event_name, task_name)`**
  Subscribes to an `EventEmitter` event using an OmniFlux `task` name (passed as a string, e.g. `"on_ping"`).

- **`node_get(target, prop)`**
  Reads a property from a Node.js object.

- **`node_set(target, prop, value)`**
  Sets a property on a Node.js object and returns the value.

## Example

```omniflux
include "stdlib/node.of"

define task on_ping(msg) {
    print("Received event:", msg)
}

on start {
    events_mod = node_use("events")
    EventEmitter = node_get(events_mod, "EventEmitter")
    emitter = node_new(EventEmitter, [])
    node_on(emitter, "ping", "on_ping")
    node_call(emitter, "emit", ["ping", "hello from OmniFlux"])
}
```
