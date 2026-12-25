/*
    This file is a part of myTinyTodo.
    (C) Copyright 2010,2020-2025 Max Pozdeev <maxpozdeev@gmail.com>
    Licensed under the GNU GPL version 2 or any later. See file COPYRIGHT for details.
*/

"use strict";

/**
 * @class
 */
function MytinytodoAjaxApi(props)
{
    if (typeof mytinytodo !== 'object') {
        throw "mytinytodo global object is not found!";
    }
    this.useREST = true;

    if (props.hasOwnProperty('useREST')) {
        this.useREST = !!props.useREST;
    }

    if (props.hasOwnProperty('errorCallback')) {
        this.errorCallback = props.errorCallback;
    }
}

MytinytodoAjaxApi.prototype = {

    /**
     * required method
     * @param {string} action
     * @param {Object.<string, any>} [params]
     * @param {ApiDriverCallback} [callback]
     *
     * @callback ApiDriverCallback
     * @param {object} json
     */
    request(action, params, callback) {
        if (typeof this[action] !== 'function') {
            throw "Unknown ApiDriver action: " + action;
        }
        this[action](params, function(json){
            if (!json.ok && json.denied) {
                mytinytodo.errorDenied();
            }
            if (callback) {
                callback.call(mytinytodo, json)
            }
        });
    },


    /**
     *
     * @param {string} url
     * @param {string} method
     * @param {Object.<string, any>} [params]
     * @param {JsonApiCallback} [callback]
     * @param {JsonApiErrorCallback} [errorCallback]
     * @callback JsonApiCallback
     * @param {object} json
     * @callback JsonApiErrorCallback
     * @param {string} msg
     * @param {object} obj
     */
    jsonRequest(url, method, params, callback, errorCallback) {
        const obj = {
            method: method,
            credentials: 'same-origin', // old browsers
            headers: {
                'Content-Type': 'application/json',
                'MTT-Token': mytinytodo.options.token,
            }
        };
        if (method !== 'GET')
            obj.body = JSON.stringify(params);

        fetch(url, obj)
        .then((response) => {
            if (!response.ok)
                throw response;
            return response.json();
        })
        .then(json => {
            return callback(json)
        }, (e) => {
            let s = '';
            if (e instanceof Error) s = "Request failed: unexpected response content";
            else if (e instanceof Response) {
                s = "Request failed with HTTP status: " + e.status + ' ' + e.statusText;
                if (e.headers.get("Content-Type")?.indexOf("application/json") === 0)
                    s += ".\n Try to reload the page.";
            }
            else s = "Unexpected fetch() error";
            console.log(s, e);
            if (errorCallback)
                errorCallback(s, e);
            else if (this.errorCallback)
                this.errorCallback(s, e);
        });
    },


    loadTasks(params, callback) {
        const endpoint = mytinytodo.options.username ? `user/${encodeURIComponent(mytinytodo.options.username)}/tasks` : 'tasks';
        let q = '';
        if (params.search && params.search != '') q += '&s=' + encodeURIComponent(params.search);
        if (params.tag && params.tag != '') q += '&t=' + encodeURIComponent(params.tag);
        if (params.due && params.due != '') q += '&due=' + encodeURIComponent(params.due);
        if (params.searchOptions) q += '&so=' + encodeURIComponent(params.searchOptions);
        if (params.limit) q += '&limit=' + parseInt(params.limit);
        if (params.page)  q += '&page=' + parseInt(params.page);
        if (typeof params.showSubtasks !== 'undefined') q += '&showSubtasks=' + (params.showSubtasks ? 1 : 0);
        if (params.saveCompl && params.saveCompl != 0) q += '&saveCompl=1';
        if (params.saveSort && params.saveSort != 0) q += '&saveSort=1';
        if (params.saveShowSubtasks && params.saveShowSubtasks != 0) q += '&saveShowSubtasks=1';

        $.getJSON(mytinytodo.apiUrl + endpoint + (mytinytodo.apiUrl.indexOf('?') > -1 ? '&' : '?') +
            'list='+params.list+'&compl='+params.compl+'&sort='+params.sort+q,
            callback);
    },


    newTask(params, callback) {
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks',
            method: 'POST',
            contentType : 'application/json',
            data: JSON.stringify({
                action: 'newSimple',
                list: params.list,
                title: params.title,
                tag: params.tag,
                parentId: params.parentId,
            }),
            success: callback,
            dataType: 'json'
        });
    },


    fullNewTask(params, callback) {
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks',
            method: 'POST',
            contentType : 'application/json',
            data: JSON.stringify({
                action: 'newFull',
                list: params.list,
                title: params.title,
                note: params.note,
                prio: params.prio,
                tags: params.tags,
                duedate: params.duedate,
                parentId: params.parentId,
                /* tag: params.tag, // We do not send current tag filter, autotag should set it in the form and include in tags */
            }),
            success: callback,
            dataType: 'json'
        });
    },


    editTask(params, callback) {
        const data = {
            action: 'edit',
            title: params.title,
            note: params.note,
            prio: params.prio,
            tags: params.tags,
            duedate: params.duedate,
            parentId: params.parentId,
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks/' + encodeURIComponent(params.id),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },


    editNote(params, callback) {
        const data = {
            action: 'note',
            note: params.note
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks/' + encodeURIComponent(params.id),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },


    completeTask(params, callback) {
        const data = {
            action: 'complete',
            compl: params.compl
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks/' + encodeURIComponent(params.id),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },


    deleteTask(params, callback) {
        const data = {
            action: 'delete',
        };
        if (!this.useREST) data['_method'] = 'DELETE';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks/' + encodeURIComponent(params.id),
            method: this.useREST ? 'DELETE' : 'POST',
            contentType : 'application/json', // contentType and data are required if method is POST
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },


    setTaskPriority(params, callback) {
        const data = {
            action: 'priority',
            prio: params.priority,
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks/' + encodeURIComponent(params.id),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },


    /**
     * Place task immediately after or before the anchor task.
     * params: { id, afterId } or { id, beforeId }
     */
    changeTaskPosition(params, callback) {
        const data = {};
        if (typeof params.afterId !== 'undefined') {
            data.afterId = parseInt(params.afterId);
        }
        else {
            data.beforeId = parseInt(params.beforeId);
        }
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks/' + encodeURIComponent(params.id) + '/position',
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    suggestParent(params, callback) {
        const query = {
            list: params.list,
            q: params.q
        };
        if (params.exclude) query.exclude = params.exclude;
        $.getJSON(mytinytodo.apiUrl + 'tasks/suggestParent', query, callback);
    },

    suggestChild(params, callback) {
        const query = {
            list: params.list,
            q: params.q
        };
        if (params.exclude) query.exclude = params.exclude;
        $.getJSON(mytinytodo.apiUrl + 'tasks/suggestChild', query, callback);
    },

    taskRelationships(params, callback) {
        let url = mytinytodo.apiUrl + 'tasks/' + encodeURIComponent(params.id) + '/relationships';
        if (params.noParent) url += '?noParent=1';
        $.getJSON(url, callback);
    },

    setTaskParent(params, callback) {
        const data = {
            action: 'parent',
            parentId: params.parentId
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks/' + encodeURIComponent(params.id),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    suggestTags(params, callback) {
        const username = params.username || mytinytodo.options.username;
        $.getJSON(mytinytodo.apiUrl + 'user/' + encodeURIComponent(username) +
            '/suggestTags/' + encodeURIComponent(params.list), {q:params.q}, callback);
    },

    tagCloud(params, callback) {
        const username = params.username || mytinytodo.options.username;
        $.getJSON(mytinytodo.apiUrl + 'user/' + encodeURIComponent(username) +
            '/tags/' + encodeURIComponent(params.list), callback);
    },

    moveTask(params, callback) {
        const data = {
            action: 'move',
            from: params.from,
            to: params.to
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks/' + encodeURIComponent(params.id),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    parseTaskStr(params, callback) {
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks/parseTitle',
            method: 'POST',
            contentType : 'application/json',
            data: JSON.stringify({
                list: params.list,
                title: params.title,
                tag: params.tag ,
            }),
            success: callback,
            dataType: 'json'
        });
    },

    previewNote(params, callback) {
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks/previewNote',
            method: 'POST',
            contentType : 'application/json',
            data: JSON.stringify({
                note: params.note
            }),
            success: callback,
            dataType: 'json'
        });
    },

    newTaskCounter(params, callback) {
        fetch(mytinytodo.apiUrl + 'tasks/newTaskCounter', {
            method: 'POST',
            credentials: 'same-origin', // old browsers
            headers: {
                'Content-Type': 'application/json',
                'MTT-Token': mytinytodo.options.token,
            },
            body: JSON.stringify(params)
        })
        .then((response) => {
            if (!response.ok && response.headers.get("Content-Type")?.indexOf("application/json") !== 0) {
                throw response;
            }
            return response.json();
        })
        .catch((e) => {
            if (e instanceof Error) console.log("newTaskCounter fetch error: ", e);
            else console.log("newTaskCounter fetch error, HTTP status code: " + e.status); //e is Response
        })
        .then(json => {
            callback(json)
        });
    },


    // Lists
    loadLists(params, callback) {
        const endpoint = params.username ? `user/${encodeURIComponent(params.username)}/lists` : 'lists';
        $.getJSON(mytinytodo.apiUrl + endpoint, callback);
    },

    addList(params, callback) {
        $.ajax({
            url: mytinytodo.apiUrl + 'lists',
            method: 'POST',
            contentType : 'application/json',
            data: JSON.stringify({
                action: 'new',
                name: params.name,
            }),
            success: callback,
            dataType: 'json'
        });

    },

    deleteList(params, callback) {
        const data = {
            action: 'delete',
        };
        if (!this.useREST) data['_method'] = 'DELETE';
        $.ajax({
            url: mytinytodo.apiUrl + 'lists/' + encodeURIComponent(params.list),
            method: this.useREST ? 'DELETE' : 'POST',
            contentType : 'application/json', // contentType and data are required if method is POST
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    renameList(params, callback) {
        const data = {
            action: 'rename',
            name: params.name,
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'lists/' + encodeURIComponent(params.list),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    setSort(params, callback) {
        const data = {
            action: 'sort',
            name: params.name,
            sort: params.sort
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'lists/' + encodeURIComponent(params.list),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    publishList(params, callback) {
        const data = {
            action: 'publish',
            publish: params.publish,
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'lists/' + encodeURIComponent(params.list),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    enableFeedKey(params, callback) {
        const data = {
            action: 'enableFeedKey',
            enable: params.enable,
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'lists/' + encodeURIComponent(params.list),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    setShowNotesInList(params, callback) {
        const data = {
            action: 'showNotes',
            shownotes: params.shownotes,
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'lists/' + encodeURIComponent(params.list),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    setHideList(params, callback) {
        const data = {
            action: 'hide',
            hide: params.hide,
            order: params.order,
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'lists/' + encodeURIComponent(params.list),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    changeListOrder(params, callback) {
        const data = {
            action: 'order',
            order: params.order
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'lists',
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    clearCompletedInList(params, callback) {
        const data = {
            action: 'clearCompleted',
        };
        if (!this.useREST) data['_method'] = 'PUT';
        $.ajax({
            url: mytinytodo.apiUrl + 'lists/' + encodeURIComponent(params.list),
            method: this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },


    /* Multiple tasks */

    completeTasks(params, callback) {
        const data = {
            ids: params.ids,
            compl: params.compl ? true : false,
        }
        if (!this.useREST) data['_method'] = 'PATCH';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks',
            method: this.useREST ? 'PATCH' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    moveTasks(params, callback) {
        const data = {
            ids: params.ids,
            listId: params.listId,
        }
        if (!this.useREST) data['_method'] = 'PATCH';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks',
            method: this.useREST ? 'PATCH' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    copyTasks(params, callback) {
        const data = {
            ids: params.ids,
            copyToListId: params.listId,
        }
        if (params.keepDates) data.keepDates = true;
        if (!this.useREST) data['_method'] = 'PATCH';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks',
            method: this.useREST ? 'PATCH' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    setTasksTags(params, callback) {
        const data = {
            ids: params.ids
        };
        if (params.tagsAdd) data.tagsAdd = params.tagsAdd;
        if (params.tagsRemove) data.tagsRemove = params.tagsRemove;
        if (!this.useREST) data['_method'] = 'PATCH';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks',
            method: this.useREST ? 'PATCH' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },

    deleteTasks(params, callback) {
        const data = {
            ids: params.ids
        }
        if (!this.useREST) data['_method'] = 'DELETE';
        $.ajax({
            url: mytinytodo.apiUrl + 'tasks',
            method: this.useREST ? 'DELETE' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            success: callback,
            dataType: 'json'
        });
    },


    /* Auth */

    login(params, callback, errorCallback) {
        this.jsonRequest(mytinytodo.apiUrl + 'login', 'POST', {
            username: params.username,
            password: params.password
        }, callback, errorCallback);
    },

    logout(params, callback) {
        $.ajax({
            url: mytinytodo.apiUrl + 'logout',
            method: 'POST',
            success: callback,
            dataType: 'json'
        });
    },

    resetPassword(params, callback, errorCallback) {
        this.jsonRequest(mytinytodo.apiUrl + 'resetPassword', 'POST', {
            email: params.email
        }, callback, errorCallback);
    },

    newPassword(params, callback, errorCallback) {
        this.jsonRequest(mytinytodo.apiUrl + 'newPassword', 'POST', {
            email: params.email,
            code: params.code,
            newpassword: params.newpassword,
            newpassword2: params.newpassword2,
        }, callback, errorCallback);
    },


    /* Extension Settings */

    saveExtensionSettings(ext, params, callback) {
        const data = {};
        Object.assign(data, params);
        if (!this.useREST) data['_method'] = 'PUT';
        else delete data['_method'];
        $.ajax({
            url: mytinytodo.apiUrl + 'ext-settings/' + ext,
            method:  this.useREST ? 'PUT' : 'POST',
            contentType : 'application/json',
            data: JSON.stringify(data),
            dataType: 'json',
            success: callback
        });
    },

    actionExtensionSettings(ext, action, method, params, callback) {
        const endpoint = mytinytodo.apiUrl + 'ext/' + ext + '/' + action;
        if (params instanceof FormData) {
            $.ajax({
                url: endpoint,
                method: method.toUpperCase, // POST
                contentType : false,
                data: formData,
                processData: false,
                success: callback
            });
        }
        else {
            const data = {};
            Object.assign(data, params);
            let _method = method.toUpperCase();
            if (_method !== 'GET' && _method !== 'POST' && !this.useREST) {
                data['_method'] = _method;
                _method = 'POST';
            }
            else delete data['_method'];
            $.ajax({
                url: endpoint,
                method: _method,
                contentType : 'application/json',
                data: data,
                dataType: 'json',
                success: callback
            });
        }
    },


    /* Control Panel */

    controlPanelAction(action, params, callback, errorCallback)
    {
        const endpoint = mytinytodo.apiUrl + 'cp/' + action;
        if (params instanceof FormData) {
            $.ajax({
                url: endpoint,
                method: 'POST',
                contentType : false,
                data: params,
                processData: false,
                mttErrorCallback: errorCallback,
                success: callback
            });
        }
        else {
            $.ajax({
                url: endpoint,
                method: 'POST',
                contentType : 'application/json',
                data: JSON.stringify(params ? params : {}),
                dataType: 'json',
                mttErrorCallback: errorCallback,
                success: callback
            });
        }
    }

};
