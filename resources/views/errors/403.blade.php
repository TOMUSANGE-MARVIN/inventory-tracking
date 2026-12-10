@extends('errors::layout')

@section('code', '403')
@section('title', __('No access'))
@section('message', __($exception->getMessage() ?: 'Your account doesn\'t have access to this page. Ask Head Office if you think it should.'))
